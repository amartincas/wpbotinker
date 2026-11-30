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
use Illuminate\Support\Facades\DB;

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
 *
 * Besides those windowed, validated flags, each prospect carries what has
 * been observed up to now, with no window (the monitoring view): the bot's
 * first message after the entry and whether the customer wrote after it;
 * the presentation (FunnelStates::markOpeningSent(); deduced only for an
 * entry before botinker.conversion_metrics.presentation_deduction_cutoff, when
 * recording began: an entry typed "nuevo" or "contacto_previo" got the opening
 * as its reply) and whether the customer wrote after it; the plan list shown after
 * the entry (conversations.offers_shown); and its payments' outcome so far.
 */
class ConversionMetrics
{
    public const RECEIPT_DAYS = 7;

    public const MATURITY_DAYS = 9;

    public const HORIZON_DAYS = 30;

    public const MAX_ENTRY_SECONDS = 2;

    public const MAX_TURN_SECONDS = 1;

    public function report(ConversionFilter $filter, ?CarbonInterface $now = null): ConversionReport
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();

        return new ConversionReport($filter, $now, $this->prospects($filter, $now), $this->conversationsStarted($filter));
    }

    /**
     * The same report, kept for the dashboard's refresh interval
     * (botinker.conversion_metrics.refresh_seconds): each widget asks for it.
     * Cached as plain arrays (cache.serializable_classes allows no objects),
     * with the time it was measured at. forget() measures it again.
     */
    public function cachedReport(ConversionFilter $filter): ConversionReport
    {
        $cached = Cache::remember($filter->cacheKey(), self::refreshSeconds(), function () use ($filter) {
            $now = CarbonImmutable::now()->utc();

            return ['at' => $now->getTimestamp(), 'conversations' => $this->conversationsStarted($filter), 'rows' => $this->prospects($filter, $now)->map->toArray()->all()];
        });

        return new ConversionReport(
            $filter,
            CarbonImmutable::createFromTimestampUTC($cached['at']),
            collect($cached['rows'])->map(ConversionProspect::fromArray(...)),
            $cached['conversations'],
        );
    }

    /** The next cachedReport() of this filter measures again. */
    public function forget(ConversionFilter $filter): void
    {
        Cache::forget($filter->cacheKey());
    }

    /**
     * The instant presentations began to be recorded (opening_sent_at), in UTC
     * (botinker.conversion_metrics.presentation_deduction_cutoff): only an
     * entry before it may have its presentation deduced. Not set, or not a
     * date: nothing is deduced.
     */
    public static function presentationDeductionCutoff(): ?CarbonImmutable
    {
        $value = config('botinker.conversion_metrics.presentation_deduction_cutoff');

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($value), 'UTC')->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    public static function refreshSeconds(): int
    {
        return max(10, (int) config('botinker.conversion_metrics.refresh_seconds', 60));
    }

    /**
     * Conversations of the store started in the period, one per phone, the
     * alert phone and internal numbers left out. A conversation has no
     * product when it starts: this is the store's, never one product's.
     */
    public function conversationsStarted(ConversionFilter $filter): int
    {
        $store = Store::find($filter->storeId);

        if ($store === null) {
            return 0;
        }

        $excluded = $this->excluded($store, $filter);

        return DB::table('conversations')->where('store_id', $store->id)
            ->where('created_at', '>=', $filter->from)->where('created_at', '<', $filter->to)
            ->pluck('customer_phone')
            ->map(fn ($phone) => self::digits($phone))
            ->reject(fn (string $phone) => $phone === '' || in_array($phone, $excluded, true))
            ->unique()->count();
    }

    /** @return list<string> the store's alert phone and the filter's internal numbers, digits only */
    private function excluded(Store $store, ConversionFilter $filter): array
    {
        return array_values(array_filter([self::digits($store->alert_phone), ...array_map(self::digits(...), $filter->internalPhones)]));
    }

    /**
     * @return Collection<int, ConversionProspect>
     */
    public function prospects(ConversionFilter $filter, ?CarbonInterface $now = null): Collection
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();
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

        // Up to now as well: the windowed flags check their own limits, the observed ones need all that happened.
        $after = $now->addSecond();
        $messages = $this->messages($store, $people->keys(), self::later($filter->to->addDays(self::RECEIPT_DAYS), $after));
        $versions = SalesFunnel::where('product_id', $product->id)->where('store_id', $store->id)
            ->get(['id', 'version', 'product_snapshot', 'published_at']);
        $payments = $this->payments($store, $product, $filter->from, self::later($filter->to->addDays(self::HORIZON_DAYS), $after));

        $prospects = $people->map(function (array $person, string $phone) use ($messages, $versions, $payments) {
            $entry = $person['entrada'];
            $own = $messages->get($phone, collect());
            $stamp = $person['stamp'];
            $deduced = $this->entryType($own, $entry, $this->versionAt($versions, $entry), $versions);

            if ($stamp !== null) {
                $version = $versions->firstWhere('id', $stamp['sales_funnel_id']);
                $type = $stamp['prior_user_messages'] === 0 ? ConversionFilter::ENTRY_NEW : ConversionFilter::ENTRY_PREVIOUS_CONTACT;
            } else {
                $version = $this->versionAt($versions, $entry);
                $type = $deduced;
            }

            $paymentsOf = $payments->get($phone, collect());

            return $this->prospect($phone, $person, $type, $own, $version, $paymentsOf, $this->observed($person, $own, $deduced, $paymentsOf));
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
        $excluded = $this->excluded($store, $filter);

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
                'conversation_funnel_states.entry_message_id', 'conversation_funnel_states.opening_sent_at', 'conversations.offers_shown',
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
                'entry_message_id' => $state->entry_message_id !== null ? (int) $state->entry_message_id : null,
                'opening_sent_at' => $state->opening_sent_at !== null ? CarbonImmutable::parse($state->opening_sent_at, 'UTC') : null,
                'offer_shown_at' => self::offerShownAt($state->offers_shown, $product->id),
            ])
            ->reject(fn (array $state) => $state['phone'] === '' || in_array($state['phone'], $excluded, true))
            ->groupBy('phone')
            ->map(function (Collection $states) {
                $first = $states->sort(fn (array $a, array $b) => [$a['entrada']->getTimestamp(), $a['id']] <=> [$b['entrada']->getTimestamp(), $b['id']])->first();

                return ['entries' => $states->count()] + $first;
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
    private function prospect(string $phone, array $person, string $entryType, Collection $messages, ?SalesFunnel $version, Collection $payments, array $observed): ConversionProspect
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
            initialAt: $observed['initialAt'],
            repliedInitial: $observed['repliedInitial'],
            presentationAt: $observed['presentationAt'],
            presentationDeduced: $observed['presentationDeduced'],
            repliedPresentation: $observed['repliedPresentation'],
            offerShown: $observed['offerShown'],
            planObserved: $observed['planObserved'],
            receiptObserved: $observed['receiptObserved'],
            paidObserved: $observed['paidObserved'],
            paymentState: $observed['paymentState'],
            lastActivityAt: $observed['lastActivityAt'],
        );
    }

    /**
     * What happened after the entry up to now, with no window (see the class).
     *
     * @param  array<string, mixed>  $person
     * @param  Collection<int, array{id: int, role: string, at: CarbonImmutable}>  $messages
     * @param  Collection<int, array<string, mixed>>  $payments
     * @return array<string, mixed> ConversionProspect's observed arguments
     */
    private function observed(array $person, Collection $messages, string $deducedType, Collection $payments): array
    {
        $entry = $person['entrada'];
        // The message that made the entry: recorded, else the customer's last one up to the entry, as the entry type reads it.
        $recorded = $person['entry_message_id'] !== null;
        $trigger = $recorded
            ? $messages->firstWhere('id', $person['entry_message_id'])
            : $messages->filter(fn (array $m) => $m['role'] === 'user' && $m['at']->getTimestamp() <= $entry->getTimestamp())->sortByDesc('id')->first();
        // A deduced trigger may be a message of an earlier conversation: its reply is only this entry's
        // if it came at most MAX_ENTRY_SECONDS before the entry, as the entry type reads the turn.
        $earliest = $entry->subSeconds(self::MAX_ENTRY_SECONDS);
        $initial = $messages
            ->filter(fn (array $m) => $m['role'] === 'assistant' && ($trigger !== null ? $m['id'] > $trigger['id'] : $m['at']->gte($entry))
                && ($recorded || $m['at']->gte($earliest)))
            ->sortBy('id')->first();
        $userAfter = fn (callable $test) => $messages->contains(fn (array $m) => $m['role'] === 'user' && $test($m));

        // Recorded when it went out, whenever the entry was. Deduced only for an entry from before
        // recording began (the cutoff): one since then without the mark got no presentation.
        $presentation = $person['opening_sent_at'];
        $cutoff = self::presentationDeductionCutoff();
        $deduced = $presentation === null && $initial !== null && $cutoff !== null && $entry->lt($cutoff)
            && in_array($deducedType, [ConversionFilter::ENTRY_NEW, ConversionFilter::ENTRY_PREVIOUS_CONTACT], true);

        $own = $payments->filter(fn (array $p) => $p['created_at']->gte($entry));
        $lastUser = $messages->filter(fn (array $m) => $m['role'] === 'user' && $m['at']->gt($entry))->max(fn (array $m) => $m['at']->getTimestamp());

        return [
            'initialAt' => $initial !== null ? $initial['at']->getTimestamp() : null,
            'repliedInitial' => $initial !== null && $userAfter(fn (array $m) => $m['id'] > $initial['id']),
            'presentationAt' => $presentation?->getTimestamp() ?? ($deduced ? $initial['at']->getTimestamp() : null),
            'presentationDeduced' => $deduced,
            'repliedPresentation' => match (true) {
                $presentation !== null => $userAfter(fn (array $m) => $m['at']->gt($presentation)),
                $deduced => $userAfter(fn (array $m) => $m['id'] > $initial['id']),
                default => false,
            },
            'offerShown' => $person['offer_shown_at'] !== null && $person['offer_shown_at']->gte($entry),
            'planObserved' => $own->isNotEmpty(),
            'receiptObserved' => $own->contains(fn (array $p) => $p['first_receipt'] !== null),
            'paidObserved' => $own->contains(fn (array $p) => $p['status'] === Payment::STATUS_CONFIRMED),
            'paymentState' => match (true) {
                $own->contains(fn (array $p) => $p['status'] === Payment::STATUS_CONFIRMED) => ConversionProspect::PAYMENT_CONFIRMED,
                $own->contains(fn (array $p) => $p['status'] === Payment::STATUS_UNDER_REVIEW) => ConversionProspect::PAYMENT_IN_REVIEW,
                $own->contains(fn (array $p) => in_array($p['status'], [Payment::STATUS_PENDING, Payment::STATUS_NOT_REFLECTED], true)) => ConversionProspect::PAYMENT_OPEN,
                default => null,
            },
            'lastActivityAt' => max($entry->getTimestamp(), (int) $lastUser),
        ];
    }

    /** When the product's plan list was last shown in the conversation (conversations.offers_shown), if ever. */
    private static function offerShownAt(mixed $offersShown, int $productId): ?CarbonImmutable
    {
        $shown = is_string($offersShown) ? json_decode($offersShown, true) : $offersShown;
        $at = is_array($shown) ? ($shown[(string) $productId] ?? null) : null;

        try {
            return is_string($at) ? CarbonImmutable::parse($at)->utc() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function later(CarbonImmutable $a, CarbonImmutable $b): CarbonImmutable
    {
        return $a->gt($b) ? $a : $b;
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
