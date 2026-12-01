<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\WhatsAppMessage;
use App\Platform\Commerce\CommerceResponder;
use App\Platform\Commerce\StoreMessenger;
use App\Platform\Funnel\GuidedFunnel;
use App\Platform\Funnel\SalesFunnelVersions;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One reminder of a pending payment of a knowledge store, as free text inside
 * WhatsApp's 24-hour window and never as a template. Whether it goes, after
 * how many hours and with which text is the strategy's: the active guided
 * funnel version of the payment's product (GuidedFunnel::paymentReminder()),
 * read when it is queued and again when it runs; its own message or, without
 * one, the Core's (CommerceResponder::paymentReminder()). A version without
 * it sends none. It is queued when the payment starts and goes out after
 * those hours of silence, counted from the payment or from the customer's
 * last message when they wrote later, within the allowed hours of the
 * reactivations (SendProspectReactivation::allowedAt()).
 *
 * Only while the payment is still pending, with no receipt and within its
 * window (a payment replaced by another plan is expired); never to a
 * conversation a human took, nor to a customer who asked to stop or refused,
 * nor when the reminder was the last thing the chat already told them.
 *
 * At most one per payment: just before the send, a single conditional
 * update reserves it (payments.payment_reminder_attempted_at, only while the
 * payment is still pending, without receipt and unreserved), so two jobs
 * never both send it and a run after the reservation sends nothing. The
 * reservation is the attempt, not the delivery: PAYMENT_REMINDER_SENT says
 * WhatsApp accepted it, PAYMENT_REMINDER_FAILED that it did not or did not
 * answer. A failed send is never retried: WhatsApp may have taken a message
 * whose answer was lost, and a second one would repeat it.
 */
class SendPaymentReminder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public const EVENT_KEY = 'payment_reminder';

    private const TIMESTAMP = 'Y-m-d H:i:s';

    /**
     * @param  string  $dueAt  when this job was meant to run: a job run earlier
     *                          for that same time is never queued again
     */
    public function __construct(
        public readonly int $paymentId,
        public readonly string $dueAt,
    ) {}

    /**
     * Queues the reminder of a payment that just started, after the commit
     * that created it. Never throws: the payment already started.
     */
    public static function scheduleFor(Payment $payment): void
    {
        try {
            $reminder = self::configured($payment);

            if ($reminder === null) {
                return;
            }

            $due = SendProspectReactivation::allowedAt($payment->created_at->copy()->addHours($reminder['after_hours']));

            self::dispatch($payment->id, self::stamp($due))->delay($due)->afterCommit();
        } catch (Throwable $e) {
            Log::error('PAYMENT_REMINDER_SCHEDULE_FAILED', ['payment_id' => $payment->id, 'error' => $e::class]);
        }
    }

    /**
     * The reminder the strategy of the payment's product configures: its
     * active guided funnel version, in a knowledge store. Null for none.
     *
     * @return array{after_hours: int, message: string|null}|null
     */
    private static function configured(Payment $payment): ?array
    {
        if (! $payment->store?->usesKnowledgeMode() || $payment->product === null) {
            return null;
        }

        $active = app(SalesFunnelVersions::class)->active($payment->product);

        return $active ? GuidedFunnel::paymentReminder($active->definition ?? []) : null;
    }

    public function handle(StoreMessenger $messenger, CommerceResponder $commerce): void
    {
        $payment = Payment::with(['store', 'product', 'customer'])->find($this->paymentId);

        if ($payment === null || ! $payment->store?->usesKnowledgeMode() || $payment->customer === null || $payment->product === null) {
            $this->skip('not_applicable', $payment);

            return;
        }

        if ($reason = $this->paymentIneligibility($payment)) {
            $this->skip($reason, $payment);

            return;
        }

        // The strategy now: a version published meanwhile decides, or turns it off.
        $reminder = self::configured($payment);
        $phone = (string) $payment->customer->customer_phone;
        $conversation = Conversation::where('store_id', $payment->store_id)->where('customer_phone', $phone)->first();

        if ($reminder === null || $conversation?->last_session_at === null) {
            $this->skip($reminder === null ? 'disabled' : 'no_conversation', $payment);

            return;
        }

        $hours = $reminder['after_hours'];

        // The customer wrote after the payment started: the hours count again from that message.
        $since = $conversation->last_session_at->gt($payment->created_at) ? $conversation->last_session_at : $payment->created_at;
        $due = SendProspectReactivation::allowedAt($since->copy()->addHours($hours));
        $now = now();

        if ($now->lt($due) || ! SendProspectReactivation::allowedAt($now)->equalTo($now)) {
            $next = $now->lt($due) ? $due : SendProspectReactivation::allowedAt($now);

            // Queued once more only for a new time: a job run early for its own time ends here.
            if (self::stamp($next) !== $this->dueAt) {
                self::dispatch($payment->id, self::stamp($next))->delay($next);
            }

            $this->skip(self::stamp($next) !== $this->dueAt ? 'rescheduled' : 'not_due', $payment);

            return;
        }

        $text = $reminder['message'] ?? $commerce->paymentReminder($payment->store, $payment->product, $payment);

        if ($reason = $this->conversationIneligibility($payment, $conversation, $phone, $text)) {
            $this->skip($reason, $payment);

            return;
        }

        if (! $messenger->windowOpen($payment->store, $phone)) {
            $this->skip('window_closed', $payment);

            return;
        }

        if (! $this->reserve($payment)) {
            // Another job reserved it, or the payment moved on since it was read: nothing to send.
            $this->skip('not_reserved', $payment);

            return;
        }

        $wamid = $messenger->sendInWindow($payment->store, $phone, $text, self::EVENT_KEY, $payment->product->domain_key);

        if ($wamid === null) {
            Log::warning('PAYMENT_REMINDER_FAILED', ['store_id' => $payment->store_id, 'payment_id' => $payment->id]);

            return;
        }

        Log::info('PAYMENT_REMINDER_SENT', ['store_id' => $payment->store_id, 'payment_id' => $payment->id, 'wamid' => $wamid]);
    }

    /**
     * Reserves the payment's one attempt, in a single update that also checks
     * it is still pending, without receipt, unexpired and unreserved: true only
     * for the job that reserved it.
     */
    private function reserve(Payment $payment): bool
    {
        return Payment::whereKey($payment->id)
            ->where('status', Payment::STATUS_PENDING)
            ->whereNull('receipt_submitted_at')
            ->whereNull('payment_reminder_attempted_at')
            ->where('expires_at', '>', now())
            ->whereDoesntHave('receipts')
            ->update(['payment_reminder_attempted_at' => now()]) === 1;
    }

    /** Why the payment no longer gets its reminder: already attempted, paid, reviewed, replaced or past its window. */
    private function paymentIneligibility(Payment $payment): ?string
    {
        return match (true) {
            $payment->payment_reminder_attempted_at !== null => 'already_attempted',
            $payment->status !== Payment::STATUS_PENDING => $payment->status,
            $payment->receipt_submitted_at !== null || $payment->receipts()->exists() => 'receipt',
            ! $payment->expires_at?->isFuture() => 'expired',
            default => null,
        };
    }

    private function conversationIneligibility(Payment $payment, Conversation $conversation, string $phone, string $text): ?string
    {
        if (Lead::where('store_id', $payment->store_id)->where('customer_phone', $phone)->where('bot_active', false)->exists()) {
            return 'human';
        }

        $since = WhatsAppMessage::where('store_id', $payment->store_id)->where('customer_phone', $phone)->where('created_at', '>=', $payment->created_at);
        $fromCustomer = (clone $since)->where('role', 'user')->orderBy('created_at')->orderBy('id')->pluck('content');

        if ($conversation->reactivation_opted_out_at !== null || $fromCustomer->contains(fn ($content) => GuidedFunnel::asksToStop((string) $content))) {
            return 'opted_out';
        }

        if ($fromCustomer->isNotEmpty() && GuidedFunnel::declines((string) $fromCustomer->last())) {
            return 'declined';
        }

        // Only the reminder itself, already the last thing the chat told them since their last message, makes it redundant.
        $lastReply = (clone $since)->where('role', 'assistant')->where('created_at', '>=', $conversation->last_session_at)
            ->orderBy('created_at', 'desc')->orderBy('id', 'desc')->value('content');

        return $lastReply !== null && str_contains((string) $lastReply, $text) ? 'reminded_in_conversation' : null;
    }

    private function skip(string $reason, ?Payment $payment): void
    {
        Log::info('PAYMENT_REMINDER_SKIPPED', ['store_id' => $payment?->store_id, 'payment_id' => $this->paymentId, 'reason' => $reason]);
    }

    private static function stamp(CarbonInterface $at): string
    {
        return $at->format(self::TIMESTAMP);
    }
}
