<?php

namespace App\Platform\Commerce;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * What a conversion measurement looks at: one product of one store, the
 * prospects who entered its funnel in [from, to) (UTC), optionally only those
 * who entered with one funnel version or with one kind of entry. Internal and
 * test numbers are left out, as the store's alert phone always is.
 */
final class ConversionFilter
{
    public const ENTRY_NEW = 'nuevo';

    public const ENTRY_PREVIOUS_CONTACT = 'contacto_previo';

    public const ENTRY_AMBIGUOUS = 'ambigua';

    public const ENTRY_NO_MESSAGE = 'anomalia_sin_mensaje';

    /** The periods the dashboard offers (periodDays()). */
    public const PERIOD_TODAY = 'hoy';

    public const PERIOD_YESTERDAY = 'ayer';

    public const PERIOD_RANGE = 'rango';

    /**
     * @param  list<string>  $internalPhones  digits only, with the country code
     */
    public function __construct(
        public readonly int $storeId,
        public readonly int $productId,
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly ?int $version = null,
        public readonly ?string $entryType = null,
        public readonly array $internalPhones = [],
    ) {
        if (! $this->from->lt($this->to)) {
            throw new InvalidArgumentException('A conversion period must end after it starts.');
        }

        if ($entryType !== null && ! in_array($entryType, [self::ENTRY_NEW, self::ENTRY_PREVIOUS_CONTACT], true)) {
            throw new InvalidArgumentException("Unknown entry type [{$entryType}].");
        }
    }

    /**
     * Whole local days, from the first one's 00:00 to the 00:00 after the
     * last one, in the given time zone (the display one: America/Bogota).
     *
     * @param  list<string>  $internalPhones
     */
    public static function forLocalDays(int $storeId, int $productId, string $firstDay, string $lastDay, string $timezone, ?int $version = null, ?string $entryType = null, array $internalPhones = []): self
    {
        $from = CarbonImmutable::parse($firstDay, $timezone)->startOfDay()->utc();
        $to = CarbonImmutable::parse($lastDay, $timezone)->startOfDay()->addDay()->utc();

        return new self($storeId, $productId, $from, $to, $version, $entryType, $internalPhones);
    }

    /**
     * The first and last local day of a period: today or yesterday in the
     * time zone, or the range given (both days needed). Null while the
     * period cannot be read.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function periodDays(?string $period, ?string $firstDay, ?string $lastDay, string $timezone, ?CarbonInterface $now = null): ?array
    {
        $today = CarbonImmutable::instance($now ?? now())->setTimezone($timezone)->startOfDay();

        return match ($period) {
            self::PERIOD_TODAY => [$today->toDateString(), $today->toDateString()],
            self::PERIOD_YESTERDAY => [$today->subDay()->toDateString(), $today->subDay()->toDateString()],
            default => filled($firstDay) && filled($lastDay) ? [(string) $firstDay, (string) $lastDay] : null,
        };
    }

    /** The key a cached measurement of this filter is kept under. */
    public function cacheKey(): string
    {
        return 'conversion-metrics:'.hash('sha256', json_encode([
            $this->storeId, $this->productId, $this->from->toIso8601String(), $this->to->toIso8601String(),
            $this->version, $this->entryType, array_values($this->internalPhones),
        ]));
    }
}
