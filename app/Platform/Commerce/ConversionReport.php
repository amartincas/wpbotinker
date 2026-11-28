<?php

namespace App\Platform\Commerce;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The aggregates of a conversion measurement, all computed from its
 * prospects. A rate is only read from mature prospects (their 9 days are
 * over); before that the numbers are observed, not final.
 */
final class ConversionReport
{
    public const LOSS_NO_REPLY = 'sin_respuesta';

    public const LOSS_NO_PLAN = 'sin_plan';

    public const LOSS_NO_RECEIPT = 'sin_comprobante';

    public const LOSS_NOT_CONFIRMED = 'sin_confirmacion';

    public const LOSSES = [self::LOSS_NO_REPLY, self::LOSS_NO_PLAN, self::LOSS_NO_RECEIPT, self::LOSS_NOT_CONFIRMED];

    /**
     * @param  Collection<int, ConversionProspect>  $prospects
     */
    public function __construct(
        public readonly ConversionFilter $filter,
        public readonly CarbonImmutable $now,
        public readonly Collection $prospects,
    ) {}

    /** Every entry's windows are over: the period's end plus 9 days has passed. */
    public function isComplete(): bool
    {
        return $this->now->gte($this->filter->to->addDays(ConversionMetrics::MATURITY_DAYS));
    }

    /**
     * The validated query's columns, with the same names and definitions.
     *
     * @return array<string, int|float|string|null>
     */
    public function summary(): array
    {
        $all = $this->prospects;
        $count = fn (callable $test) => $all->filter($test)->count();
        $isNew = fn (ConversionProspect $p) => $p->entryType === ConversionFilter::ENTRY_NEW;
        $isPrevious = fn (ConversionProspect $p) => $p->entryType === ConversionFilter::ENTRY_PREVIOUS_CONTACT;
        $paid = $count(fn (ConversionProspect $p) => $p->paid());
        $new = $count($isNew);
        $previous = $count($isPrevious);
        $paidNew = $count(fn (ConversionProspect $p) => $p->paid() && $isNew($p));
        $paidPrevious = $count(fn (ConversionProspect $p) => $p->paid() && $isPrevious($p));
        $status = fn (string $status) => $count(fn (ConversionProspect $p) => $p->status() === $status);

        return [
            'cohorte' => $this->isComplete() ? 'completa' : 'INCOMPLETA: no usar',
            'prospectos' => $all->count(),
            'prospectos_nuevos' => $new,
            'prospectos_contacto_previo' => $previous,
            'entradas_ambiguas' => $count(fn (ConversionProspect $p) => $p->entryType === ConversionFilter::ENTRY_AMBIGUOUS),
            'anomalias_sin_mensaje' => $count(fn (ConversionProspect $p) => $p->entryType === ConversionFilter::ENTRY_NO_MESSAGE),
            'personas_con_varias_entradas' => $count(fn (ConversionProspect $p) => $p->entriesInPeriod > 1),
            'eligieron_plan_7d' => $count(fn (ConversionProspect $p) => $p->plan7d),
            'enviaron_comprobante_7d' => $count(fn (ConversionProspect $p) => $p->receipt7d),
            'pagos_confirmados_7d' => $paid,
            'conversion_general_pct' => self::rate($paid, $all->count()),
            'pagos_confirmados_7d_nuevos' => $paidNew,
            'conversion_nuevos_pct' => self::rate($paidNew, $new),
            'pagos_confirmados_7d_contacto_previo' => $paidPrevious,
            'conversion_contacto_previo_pct' => self::rate($paidPrevious, $previous),
            'principal_confirmado_comprobante_7_9d' => $status(ConversionProspect::PAID_RECEIPT_7_9D),
            'principal_confirmado_posterior_9d' => $status(ConversionProspect::PAID_AFTER_9D),
            'principal_en_revision' => $status(ConversionProspect::IN_REVIEW),
            'principal_no_reflejado' => $status(ConversionProspect::NOT_REFLECTED),
            'principal_rechazado' => $status(ConversionProspect::REJECTED),
            'principal_sin_pago_confirmado' => $status(ConversionProspect::NOT_PAID),
            'con_pago_confirmado_hasta_9d' => $count(fn (ConversionProspect $p) => $p->confirmed7d || $p->confirmedReceipt7to9d),
            'con_pago_confirmado_posterior_9d' => $count(fn (ConversionProspect $p) => $p->confirmedAfter9d),
            'con_pago_en_revision' => $count(fn (ConversionProspect $p) => $p->inReview),
            'con_pago_no_reflejado' => $count(fn (ConversionProspect $p) => $p->notReflected),
            'con_pago_rechazado' => $count(fn (ConversionProspect $p) => $p->rejected),
            'personas_con_varios_pagos_9d' => $count(fn (ConversionProspect $p) => $p->paymentsWithin9d > 1),
        ];
    }

    /**
     * Prospect → replied → plan → receipt → confirmed payment, each with its
     * share of the previous stage and of all the prospects.
     *
     * @return list<array{stage: string, label: string, count: int, of_previous: float|null, of_prospects: float|null}>
     */
    public function funnel(): array
    {
        $stages = [
            ['prospectos', 'Prospectos', fn () => true],
            ['respondieron', 'Respondieron', fn (ConversionProspect $p) => $p->replied],
            ['eligieron_plan_7d', 'Eligieron plan', fn (ConversionProspect $p) => $p->plan7d],
            ['enviaron_comprobante_7d', 'Enviaron comprobante', fn (ConversionProspect $p) => $p->receipt7d],
            ['pagos_confirmados_7d', 'Pago confirmado', fn (ConversionProspect $p) => $p->paid()],
        ];

        $total = $this->prospects->count();
        $previous = null;
        $rows = [];

        foreach ($stages as [$key, $label, $test]) {
            $count = $this->prospects->filter($test)->count();
            $rows[] = ['stage' => $key, 'label' => $label, 'count' => $count, 'of_previous' => $previous === null ? null : self::rate($count, $previous), 'of_prospects' => self::rate($count, $total)];
            $previous = $count;
        }

        return $rows;
    }

    /**
     * The period by local days of entry, empty days included.
     *
     * @return list<array<string, mixed>>
     */
    public function daily(string $timezone): array
    {
        return $this->buckets($timezone, 1);
    }

    /**
     * The period in blocks of three local days of entry, from its first day.
     *
     * @return list<array<string, mixed>>
     */
    public function blocks(string $timezone, int $days = 3): array
    {
        return $this->buckets($timezone, $days);
    }

    /**
     * The prospects lost at a stage, mature or not (a young one may still go on).
     *
     * @return Collection<int, ConversionProspect>
     */
    public function lostAt(string $loss): Collection
    {
        return $this->prospects->filter(fn (ConversionProspect $p) => match ($loss) {
            self::LOSS_NO_REPLY => ! $p->replied && ! $p->plan7d,
            self::LOSS_NO_PLAN => $p->replied && ! $p->plan7d,
            self::LOSS_NO_RECEIPT => $p->plan7d && ! $p->receipt7d,
            self::LOSS_NOT_CONFIRMED => $p->receipt7d && ! $p->paid(),
            default => false,
        })->values();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buckets(string $timezone, int $days): array
    {
        $start = $this->filter->from->setTimezone($timezone)->startOfDay();
        $rows = [];

        for ($day = $start; $day->utc()->lt($this->filter->to); $day = $day->addDays($days)) {
            $from = $day->utc();
            $to = $day->addDays($days)->utc();
            $to = $to->gt($this->filter->to) ? $this->filter->to : $to;
            $in = $this->prospects->filter(fn (ConversionProspect $p) => $p->enteredAt->gte($from) && $p->enteredAt->lt($to));
            $paid = $in->filter(fn (ConversionProspect $p) => $p->paid())->count();
            $mature = $this->now->gte($to->addDays(ConversionMetrics::MATURITY_DAYS));

            $rows[] = [
                'key' => $day->toDateString(),
                'from' => $day->toDateString(),
                'to' => $to->setTimezone($timezone)->subSecond()->toDateString(),
                'prospects' => $in->count(),
                'plans' => $in->filter(fn (ConversionProspect $p) => $p->plan7d)->count(),
                'receipts' => $in->filter(fn (ConversionProspect $p) => $p->receipt7d)->count(),
                'paid' => $paid,
                'mature' => $mature,
                // Only a mature bucket has a rate: a younger one may still convert.
                'conversion' => $mature ? self::rate($paid, $in->count()) : null,
            ];
        }

        return $rows;
    }

    /** MariaDB's ROUND(100 * a / b, 2): the division keeps 4 decimals first. Null without a base. */
    public static function rate(int $part, int $base): ?float
    {
        return $base === 0 ? null : round(round(100 * $part / $base, 4), 2);
    }
}
