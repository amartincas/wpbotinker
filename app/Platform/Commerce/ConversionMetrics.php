<?php

namespace App\Platform\Commerce;

use App\Models\ConversationFunnelState;
use App\Models\Payment;
use App\Models\PaymentReceipt;
use App\Models\Product;
use App\Models\SalesFunnel;
use App\Models\Store;
use App\Models\WhatsAppMessage;
use App\Platform\Funnel\GuidedFunnel;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Read-only conversion measurement of a guided funnel product: who entered
 * its funnel, who chose a plan, sent a receipt and got the payment
 * confirmed. It writes nothing and keeps no data of its own.
 *
 * It reproduces the validated read-only conversion query, step by step:
 *
 * - Prospect: one per store + phone (digits only) + product, its first
 *   conversation_funnel_states row in [from, to), leaving out the store's
 *   alert phone and the configured internal numbers. Only the funnel engine
 *   writes those rows, so only guided funnel products are measured.
 * - Entry type: T is the user's message with the highest id saved at or
 *   before the entry; A the first assistant message after T. The entry is
 *   "nuevo" or "contacto_previo" (user messages before T) only when the
 *   version active at the entry had an opening, no version was published in
 *   that same second, and T and A are each at most 2 seconds before the entry
 *   and at most 1 second apart; otherwise "ambigua". No T: an anomaly.
 * - Version at the entry: the last one published at or before it (a state's
 *   own sales_funnel_id moves with every save).
 * - Payments: the person's payments of the product created at or after the
 *   entry, the receipt's time being its payment's first payment_receipts
 *   row. Converted: a confirmed payment whose first receipt came within 7
 *   days of the entry and whose confirmation came within 9.
 *
 * Times are compared as stored (UTC). MariaDB's TRIM only removes spaces,
 * which is what the opening check does here too.
 *
 * A state stamped by its own entry turn (entry_stamped_at, FunnelStates::
 * stampEntry()) gives its version and entry type as recorded: the entry's
 * version, and "nuevo" with no earlier message of the customer or
 * "contacto_previo" otherwise; never ambiguous. States from before keep the
 * deduction above, so a period without instrumentation measures as before.
 */
class ConversionMetrics
{
    public const RECEIPT_DAYS = 7;

    public const MATURITY_DAYS = 9;

    public const HORIZON_DAYS = 30;

    public const MAX_ENTRY_SECONDS = 2;

    public const MAX_TURN_SECONDS = 1;

    private const CACHE_SECONDS = 600;

    public function report(ConversionFilter $filter, ?CarbonInterface $now = null): ConversionReport
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();

        return new ConversionReport($filter, $now, $this->prospects($filter));
    }

    /**
     * The same report, kept a few minutes: each dashboard widget asks for it.
     * Cached as plain arrays (cache.serializable_classes allows no objects).
     */
    public function cachedReport(ConversionFilter $filter): ConversionReport
    {
        $rows = Cache::remember($filter->cacheKey(), self::CACHE_SECONDS, fn () => $this->prospects($filter)->map->toArray()->all());

        return new ConversionReport($filter, CarbonImmutable::now()->utc(), collect($rows)->map(ConversionProspect::fromArray(...)));
    }

    /**
     * @return Collection<int, ConversionProspect>
     */
    public function prospects(ConversionFilter $filter): Collection
    {
        $store = Store::find($filter->storeId);
        $product = Product::where('store_id', $filter->storeId)->whereKey($filter->productId)
            ->where('access_mode', Product::ACCESS_SUBSCRIPTION)->first();

        if ($store === null || $product === null) {
            return collect();
        }

        $people = $this->people($store, $product, $filter);

        if ($people->isEmpty()) {
            return collect();
        }

        $messages = $this->messages($store, $people->keys(), $filter->to->addDays(self::RECEIPT_DAYS));
        $versions = SalesFunnel::where('product_id', $product->id)->where('store_id', $store->id)
            ->get(['id', 'version', 'product_snapshot', 'published_at']);
        $payments = $this->payments($store, $product, $filter->from, $filter->to->addDays(self::HORIZON_DAYS));

        $prospects = $people->map(function (array $person, string $phone) use ($messages, $versions, $payments) {
            $entry = $person['entrada'];
            $own = $messages->get($phone, collect());
            $stamp = $person['stamp'];

            if ($stamp !== null) {
                $version = $versions->firstWhere('id', $stamp['sales_funnel_id']);
                $type = $stamp['prior_user_messages'] === 0 ? ConversionFilter::ENTRY_NEW : ConversionFilter::ENTRY_PREVIOUS_CONTACT;
            } else {
                $version = $this->versionAt($versions, $entry);
                $type = $this->entryType($own, $entry, $version, $versions);
            }

            return $this->prospect($phone, $person, $type, $own, $version, $payments->get($phone, collect()));
        })->values();

        return $prospects
            ->when($filter->version !== null, fn ($all) => $all->where('version', $filter->version))
            ->when($filter->entryType !== null, fn ($all) => $all->where('entryType', $filter->entryType))
            ->values();
    }

    /**
     * The period's first entry of each phone, by entry time then state id.
     *
     * @return Collection<string, array{entrada: CarbonImmutable, entries: int, stamp: array<string, mixed>|null}>
     */
    private function people(Store $store, Product $product, ConversionFilter $filter): Collection
    {
        $excluded = array_filter([self::digits($store->alert_phone), ...array_map(self::digits(...), $filter->internalPhones)]);

        return ConversationFunnelState::query()
            ->join('conversations', 'conversations.id', '=', 'conversation_funnel_states.conversation_id')
            ->where('conversations.store_id', $store->id)
            ->where('conversation_funnel_states.product_id', $product->id)
            ->where('conversation_funnel_states.created_at', '>=', $filter->from)
            ->where('conversation_funnel_states.created_at', '<', $filter->to)
            ->get([
                'conversation_funnel_states.id', 'conversation_funnel_states.created_at', 'conversations.customer_phone',
                'conversation_funnel_states.entry_stamped_at', 'conversation_funnel_states.entry_sales_funnel_id', 'conversation_funnel_states.entry_prior_user_messages',
                'conversation_funnel_states.entry_referral_source_id', 'conversation_funnel_states.entry_referral_source_type',
            ])
            ->map(fn ($state) => [
                'id' => $state->id,
                'entrada' => CarbonImmutable::instance($state->created_at)->utc(),
                'phone' => self::digits($state->customer_phone),
                // Only a complete stamp counts: its version and its count of earlier messages.
                'stamp' => $state->entry_stamped_at !== null && $state->entry_sales_funnel_id !== null && $state->entry_prior_user_messages !== null ? [
                    'sales_funnel_id' => (int) $state->entry_sales_funnel_id,
                    'prior_user_messages' => (int) $state->entry_prior_user_messages,
                    'referral_source_id' => $state->entry_referral_source_id,
                    'referral_source_type' => $state->entry_referral_source_type,
                ] : null,
            ])
            ->reject(fn (array $state) => $state['phone'] === '' || in_array($state['phone'], $excluded, true))
            ->groupBy('phone')
            ->map(function (Collection $states) {
                $first = $states->sort(fn (array $a, array $b) => [$a['entrada']->getTimestamp(), $a['id']] <=> [$b['entrada']->getTimestamp(), $b['id']])->first();

                return ['entrada' => $first['entrada'], 'entries' => $states->count(), 'stamp' => $first['stamp']];
            });
    }

    /**
     * The messages of these phones in the store before $until, in insertion
     * (id) order. Nothing later is read: T and the previous messages come
     * before the entry, a reply counts within 7 days of it, and a turn's
     * answer saved after the entry already makes it ambiguous.
     *
     * @param  Collection<int, string>  $phones  digits
     * @return Collection<string, Collection<int, array{id: int, role: string, at: CarbonImmutable}>>
     */
    private function messages(Store $store, Collection $phones, CarbonImmutable $until): Collection
    {
        $wanted = $phones->flip();
        // Stored as they came: the same number may be written differently.
        $raw = WhatsAppMessage::where('store_id', $store->id)->distinct()->pluck('customer_phone')
            ->filter(fn ($phone) => $wanted->has(self::digits($phone)))->values();

        return $raw->chunk(500)->flatMap(fn ($chunk) => WhatsAppMessage::where('store_id', $store->id)
            ->whereIn('customer_phone', $chunk->all())
            ->where('created_at', '<', $until)
            ->get(['id', 'customer_phone', 'role', 'created_at']))
            ->map(fn ($message) => [
                'id' => (int) $message->id,
                'phone' => self::digits($message->customer_phone),
                'role' => $message->role,
                'at' => CarbonImmutable::instance($message->created_at)->utc(),
            ])
            ->sortBy('id')
            ->groupBy('phone');
    }

    /**
     * The product's payments created in [$from, $until), by the customer's
     * phone, each with the time of its first receipt. None created later can
     * count: every window ends within 30 days of an entry, and a receipt
     * always comes after its payment.
     *
     * @return Collection<string, Collection<int, array<string, mixed>>>
     */
    private function payments(Store $store, Product $product, CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        $payments = Payment::query()
            ->join('customers', 'customers.id', '=', 'payments.customer_id')
            ->where('payments.store_id', $store->id)
            ->where('payments.product_id', $product->id)
            ->where('payments.created_at', '>=', $from)
            ->where('payments.created_at', '<', $until)
            ->get(['payments.id', 'payments.status', 'payments.created_at', 'payments.reviewed_at', 'customers.customer_phone']);

        $firstReceipts = PaymentReceipt::whereIn('payment_id', $payments->pluck('id'))
            ->selectRaw('payment_id, MIN(created_at) AS first_at')->groupBy('payment_id')
            ->pluck('first_at', 'payment_id');

        return $payments->map(fn ($payment) => [
            'phone' => self::digits($payment->customer_phone),
            'status' => $payment->status,
            'created_at' => CarbonImmutable::instance($payment->created_at)->utc(),
            'reviewed_at' => $payment->reviewed_at ? CarbonImmutable::instance($payment->reviewed_at)->utc() : null,
            'first_receipt' => isset($firstReceipts[$payment->id]) ? CarbonImmutable::parse($firstReceipts[$payment->id], 'UTC') : null,
        ])->groupBy('phone');
    }

    /** The version active at the entry: the last one published at or before it. */
    private function versionAt(Collection $versions, CarbonImmutable $entry): ?SalesFunnel
    {
        return $versions
            ->filter(fn (SalesFunnel $version) => $version->published_at !== null && $version->published_at->getTimestamp() <= $entry->getTimestamp())
            ->sort(fn (SalesFunnel $a, SalesFunnel $b) => [$b->published_at->getTimestamp(), $b->id] <=> [$a->published_at->getTimestamp(), $a->id])
            ->first();
    }

    /**
     * @param  Collection<int, array{id: int, role: string, at: CarbonImmutable}>  $messages
     */
    private function entryType(Collection $messages, CarbonImmutable $entry, ?SalesFunnel $version, Collection $versions): string
    {
        $user = $messages->where('role', 'user');
        $trigger = $user->filter(fn (array $m) => $m['at']->getTimestamp() <= $entry->getTimestamp())->sortByDesc('id')->first();

        if ($trigger === null) {
            return ConversionFilter::ENTRY_NO_MESSAGE;
        }

        $reply = $messages->filter(fn (array $m) => $m['role'] === 'assistant' && $m['id'] > $trigger['id'])->sortBy('id')->first();
        $tie = $versions->contains(fn (SalesFunnel $v) => $v->published_at !== null && $v->published_at->getTimestamp() === $entry->getTimestamp());

        return match (true) {
            ! $this->hasOpening($version) => ConversionFilter::ENTRY_AMBIGUOUS,
            $tie => ConversionFilter::ENTRY_AMBIGUOUS,
            $reply === null || $reply['at']->getTimestamp() > $entry->getTimestamp() => ConversionFilter::ENTRY_AMBIGUOUS,
            $reply['at']->getTimestamp() - $trigger['at']->getTimestamp() > self::MAX_TURN_SECONDS => ConversionFilter::ENTRY_AMBIGUOUS,
            $entry->getTimestamp() - $trigger['at']->getTimestamp() > self::MAX_ENTRY_SECONDS,
            $entry->getTimestamp() - $reply['at']->getTimestamp() > self::MAX_ENTRY_SECONDS => ConversionFilter::ENTRY_AMBIGUOUS,
            $user->contains(fn (array $m) => $m['id'] < $trigger['id']) => ConversionFilter::ENTRY_PREVIOUS_CONTACT,
            default => ConversionFilter::ENTRY_NEW,
        };
    }

    /** The version's own snapshot had an opening (MariaDB: TRIM of spaces, JSON null and 'null' as empty). */
    private function hasOpening(?SalesFunnel $version): bool
    {
        $opening = $version?->product_snapshot['opening_message'] ?? null;

        return is_string($opening) && $opening !== 'null' && trim($opening, ' ') !== '';
    }

    /**
     * @param  array{entrada: CarbonImmutable, entries: int, stamp: array<string, mixed>|null}  $person
     * @param  Collection<int, array{id: int, role: string, at: CarbonImmutable}>  $messages
     * @param  Collection<int, array<string, mixed>>  $payments
     */
    private function prospect(string $phone, array $person, string $entryType, Collection $messages, ?SalesFunnel $version, Collection $payments): ConversionProspect
    {
        $entry = $person['entrada'];
        $day7 = $entry->addDays(self::RECEIPT_DAYS);
        $day9 = $entry->addDays(self::MATURITY_DAYS);
        $horizon = $entry->addDays(self::HORIZON_DAYS);
        $own = $payments->filter(fn (array $p) => $p['created_at']->gte($entry));

        $receiptIn = fn (array $p, CarbonImmutable $from, CarbonImmutable $to) => $p['first_receipt'] !== null && $p['first_receipt']->gte($from) && $p['first_receipt']->lt($to);
        $reviewedBefore = fn (array $p, CarbonImmutable $limit) => $p['reviewed_at'] !== null && $p['reviewed_at']->lt($limit);
        $any = fn (callable $test) => $own->contains($test);

        return new ConversionProspect(
            phone: $phone,
            enteredAt: $entry,
            entriesInPeriod: $person['entries'],
            version: $version?->version,
            entryType: $entryType,
            instrumented: $person['stamp'] !== null,
            referralSourceType: $person['stamp']['referral_source_type'] ?? null,
            referralSourceId: $person['stamp']['referral_source_id'] ?? null,
            replied: $messages->contains(fn (array $m) => $m['role'] === 'user' && $m['at']->gt($entry) && $m['at']->lt($day7)),
            paymentsWithin9d: $own->filter(fn (array $p) => $p['created_at']->lt($day9))->count(),
            plan7d: $any(fn (array $p) => $p['created_at']->lt($day7)),
            receipt7d: $any(fn (array $p) => $receiptIn($p, $entry, $day7)),
            confirmed7d: $any(fn (array $p) => $p['status'] === Payment::STATUS_CONFIRMED && $receiptIn($p, $entry, $day7) && $reviewedBefore($p, $day9)),
            confirmedReceipt7to9d: $any(fn (array $p) => $p['status'] === Payment::STATUS_CONFIRMED && $receiptIn($p, $day7, $day9) && $reviewedBefore($p, $day9)),
            confirmedAfter9d: $any(fn (array $p) => $p['status'] === Payment::STATUS_CONFIRMED && $receiptIn($p, $entry, $horizon) && $reviewedBefore($p, $horizon)
                && ($p['first_receipt']->gte($day9) || $p['reviewed_at']->gte($day9))),
            inReview: $any(fn (array $p) => $p['status'] === Payment::STATUS_UNDER_REVIEW && $receiptIn($p, $entry, $day7)),
            notReflected: $any(fn (array $p) => $p['status'] === Payment::STATUS_NOT_REFLECTED && $receiptIn($p, $entry, $day7)),
            rejected: $any(fn (array $p) => $p['status'] === Payment::STATUS_REJECTED && $receiptIn($p, $entry, $day7)),
        );
    }

    /**
     * The store's products that sell with a guided funnel (a subscription
     * and at least one guided version): the ones this measurement is for.
     *
     * @return array<int, string> id => name
     */
    public function products(int $storeId): array
    {
        $guided = SalesFunnel::where('store_id', $storeId)->get(['product_id', 'definition'])
            ->filter(fn (SalesFunnel $version) => GuidedFunnel::isGuided($version->definition ?? []))
            ->pluck('product_id')->unique();

        return Product::where('store_id', $storeId)->where('access_mode', Product::ACCESS_SUBSCRIPTION)
            ->whereIn('id', $guided)->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * @return array<int, string> version number => "vN · published date"
     */
    public function versions(int $storeId, int $productId, string $timezone): array
    {
        return SalesFunnel::where('store_id', $storeId)->where('product_id', $productId)->orderBy('version')
            ->get(['version', 'published_at'])
            ->mapWithKeys(fn (SalesFunnel $v) => [$v->version => "v{$v->version} · {$v->published_at?->setTimezone($timezone)->format('d/m/Y H:i')}"])
            ->all();
    }

    /**
     * Everything said with a phone in the store, however its number was written.
     *
     * @return Collection<int, WhatsAppMessage>
     */
    public function conversation(int $storeId, string $phone): Collection
    {
        $digits = self::digits($phone);
        $raw = WhatsAppMessage::where('store_id', $storeId)->distinct()->pluck('customer_phone')
            ->filter(fn ($stored) => self::digits($stored) === $digits)->values();

        return WhatsAppMessage::where('store_id', $storeId)->whereIn('customer_phone', $raw->all())
            ->orderBy('created_at')->orderBy('id')->get();
    }

    public static function digits(?string $phone): string
    {
        return preg_replace('/[^0-9]/', '', (string) $phone);
    }
}
