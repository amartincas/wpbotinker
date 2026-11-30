<?php

namespace App\Platform\Commerce;

use Carbon\CarbonImmutable;

/**
 * One prospect of a product: a store phone's first entry into the product's
 * funnel in the period, with what followed it. Every flag follows the
 * validated conversion query (docs: ConversionMetrics).
 */
final class ConversionProspect
{
    public const PAID_7D = 'pago_confirmado_7d';

    public const PAID_RECEIPT_7_9D = 'confirmado_comprobante_7_9d';

    public const PAID_AFTER_9D = 'confirmado_posterior_9d';

    public const IN_REVIEW = 'en_revision';

    public const NOT_REFLECTED = 'no_reflejado';

    public const REJECTED = 'rechazado';

    public const NOT_PAID = 'sin_pago_confirmado';

    /** Where the prospect is now (currentState()), from what happened so far: never an abandonment. */
    public const STATE_PAID = 'pagado';

    public const STATE_IN_REVIEW = 'comprobante_en_revision';

    public const STATE_PAYMENT_PENDING = 'pago_pendiente';

    public const STATE_ACTIVE = 'avanzando';

    public const STATE_INACTIVE = 'sin_actividad';

    public const STATES = [self::STATE_ACTIVE, self::STATE_PAYMENT_PENDING, self::STATE_IN_REVIEW, self::STATE_PAID, self::STATE_INACTIVE];

    /** The payment states currentState() reads (paymentState). */
    public const PAYMENT_CONFIRMED = 'confirmado';

    public const PAYMENT_IN_REVIEW = 'en_revision';

    public const PAYMENT_OPEN = 'abierto';

    public function __construct(
        public readonly string $phone,
        public readonly CarbonImmutable $enteredAt,
        public readonly int $entriesInPeriod,
        public readonly ?int $version,
        public readonly string $entryType,
        /** Its entry was stamped when it happened (version and entry type recorded, not deduced). */
        public readonly bool $instrumented,
        /** The Click-to-WhatsApp referral of a stamped entry: "ad" or "post", and that ad's or post's id. */
        public readonly ?string $referralSourceType,
        public readonly ?string $referralSourceId,
        public readonly bool $replied,
        public readonly int $paymentsWithin9d,
        public readonly bool $plan7d,
        public readonly bool $receipt7d,
        public readonly bool $confirmed7d,
        public readonly bool $confirmedReceipt7to9d,
        public readonly bool $confirmedAfter9d,
        public readonly bool $inReview,
        public readonly bool $notReflected,
        public readonly bool $rejected,
        // What has been observed so far, with no window: the monitoring view.
        /** The bot's first message after the entry (unix time), if it sent one. */
        public readonly ?int $initialAt = null,
        /** The customer wrote after that first message. */
        public readonly bool $repliedInitial = false,
        /** The product's presentation (opening) went out (unix time): recorded, or deduced for older entries. */
        public readonly ?int $presentationAt = null,
        public readonly bool $presentationDeduced = false,
        /** The customer wrote after the presentation. */
        public readonly bool $repliedPresentation = false,
        /** The plan list was shown after the entry (conversations.offers_shown). */
        public readonly bool $offerShown = false,
        /** A payment of the product started after the entry: a plan was chosen. */
        public readonly bool $planObserved = false,
        /** One of those payments got a receipt. */
        public readonly bool $receiptObserved = false,
        /** One of those payments is confirmed. */
        public readonly bool $paidObserved = false,
        /** The most advanced state of those payments: PAYMENT_* or null without one still in play. */
        public readonly ?string $paymentState = null,
        /** The entry or the customer's last message after it, whichever is later (unix time). */
        public readonly int $lastActivityAt = 0,
    ) {}

    /** It saw the offer: the presentation, the plan list or a plan of its own choosing. */
    public function exposed(): bool
    {
        return $this->presentationAt !== null || $this->offerShown || $this->planObserved;
    }

    /**
     * Where it stands now. Without a payment in play, a prospect who wrote
     * in the last $inactiveHours is still advancing; one who did not is only
     * without activity, never taken for lost: it may write again.
     */
    public function currentState(CarbonImmutable $now, int $inactiveHours): string
    {
        return match ($this->paymentState) {
            self::PAYMENT_CONFIRMED => self::STATE_PAID,
            self::PAYMENT_IN_REVIEW => self::STATE_IN_REVIEW,
            self::PAYMENT_OPEN => self::STATE_PAYMENT_PENDING,
            default => $now->getTimestamp() - $this->lastActivityAt <= $inactiveHours * 3600 ? self::STATE_ACTIVE : self::STATE_INACTIVE,
        };
    }

    /** @return array<string, mixed> scalars only, to be cached */
    public function toArray(): array
    {
        return ['entered_at' => $this->enteredAt->getTimestamp()] + array_diff_key(get_object_vars($this), ['enteredAt' => true]);
    }

    /** @param  array<string, mixed>  $row  from toArray() */
    public static function fromArray(array $row): self
    {
        $enteredAt = CarbonImmutable::createFromTimestampUTC($row['entered_at']);
        unset($row['entered_at']);

        return new self(...['enteredAt' => $enteredAt] + $row);
    }

    /** One outcome per prospect, by priority. */
    public function status(): string
    {
        return match (true) {
            $this->confirmed7d => self::PAID_7D,
            $this->confirmedReceipt7to9d => self::PAID_RECEIPT_7_9D,
            $this->confirmedAfter9d => self::PAID_AFTER_9D,
            $this->inReview => self::IN_REVIEW,
            $this->notReflected => self::NOT_REFLECTED,
            $this->rejected => self::REJECTED,
            default => self::NOT_PAID,
        };
    }

    public function paid(): bool
    {
        return $this->confirmed7d;
    }

    /** Its windows are over: 7 days for the receipt and 2 more for the review. */
    public function isMature(CarbonImmutable $now): bool
    {
        return $now->gte($this->enteredAt->addDays(ConversionMetrics::MATURITY_DAYS));
    }
}
