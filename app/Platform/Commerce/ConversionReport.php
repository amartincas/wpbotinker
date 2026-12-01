<?php

namespace App\Platform\Commerce;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The aggregates of a conversion measurement, all computed from its
 * prospects. summary() keeps the validated query's windowed columns (its
 * rate is final once the cohort is complete); the journey, replies, states,
 * acquisition and days are what has been observed up to now, shown from the
 * first prospect on, with no window.
 */
final class ConversionReport
{
    /** The journey's stages: key => [label, area]. */
    public const STAGES = [
        'prospectos' => ['Prospectos registrados', 'adquisicion'],
        'mensaje_inicial' => ['Recibieron el mensaje inicial', 'comercial'],
        'respondieron_inicial' => ['Respondieron al mensaje inicial', 'comercial'],
        'presentacion' => ['Recibieron la presentación comercial', 'comercial'],
        'respondieron_presentacion' => ['Respondieron a la presentación', 'comercial'],
        'plan' => ['Eligieron un plan', 'comercial'],
        'comprobante' => ['Enviaron comprobante', 'comercial'],
        'pago' => ['Pago confirmado', 'comercial'],
    ];

    /**
     * The stage a stage is measured against when it is not the one listed
     * before it. The presentation follows the bot's first message, not a
     * reply to it (most got it as the answer to their first message): the
     * stage before it is a milestone, not its base.
     */
    private const BASE_STAGES = [
        'presentacion' => 'mensaje_inicial',
    ];

    public const STATE_LABELS = [
        ConversionProspect::STATE_ACTIVE => 'Avanzando',
        ConversionProspect::STATE_PAYMENT_PENDING => 'Plan elegido, pago pendiente',
        ConversionProspect::STATE_IN_REVIEW => 'Comprobante en revisión',
        ConversionProspect::STATE_PAID => 'Pago confirmado',
        ConversionProspect::STATE_INACTIVE => 'Sin actividad reciente',
    ];

    /**
     * @param  Collection<int, ConversionProspect>  $prospects
     * @param  int|null  $conversationsStarted  the store's conversations started in the period (ConversionMetrics::conversationsStarted())
     */
    public function __construct(
        public readonly ConversionFilter $filter,
        public readonly CarbonImmutable $now,
        public readonly Collection $prospects,
        public readonly ?int $conversationsStarted = null,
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
     * The commercial journey of the period's prospects, as observed up to
     * now (no window): each stage with how many reached it, their share of
     * the prospects and of the stage before, and how many did not go on from
     * that stage. The replies are milestones, not purchase steps: a stage may
     * hold someone the stage before does not (then nobody is lost there). The
     * presentation is measured against the first message (BASE_STAGES), whose
     * label "base" names; null when the base is the stage listed before.
     *
     * The presentation's stage also says how many were recorded and how many
     * deduced (an entry from before recording began): they add up to its count.
     *
     * @return list<array{stage: string, label: string, area: string, count: int, of_total: float|null, of_previous: float|null, lost: int|null, lost_pct: float|null, base: string|null, recorded: int|null, deduced: int|null}>
     */
    public function journey(): array
    {
        $total = $this->prospects->count();
        $counts = [];
        $rows = [];

        foreach (self::STAGES as $key => [$label, $area]) {
            $count = $counts[$key] = $this->group('stage:'.$key)->count();
            $base = self::baseStage($key);
            $previous = $base === null ? null : $counts[$base];
            $lost = $previous === null ? null : $this->group('lost:'.$key)->count();
            $rows[] = [
                'stage' => $key,
                'label' => $label,
                'area' => $area,
                'count' => $count,
                'of_total' => self::rate($count, $total),
                'of_previous' => $previous === null ? null : self::rate($count, $previous),
                'lost' => $lost,
                'lost_pct' => $previous === null ? null : self::rate((int) $lost, $previous),
                'base' => isset(self::BASE_STAGES[$key]) ? self::STAGES[$base][0] : null,
            ] + $this->presentationSplit($key === 'presentacion' ? 'stage:presentacion' : null);
        }

        return $rows;
    }

    /** The stage where most prospects did not go on, if any was lost. */
    public function biggestLoss(): ?string
    {
        $worst = collect($this->journey())->filter(fn (array $row) => ($row['lost'] ?? 0) > 0)->sortByDesc('lost')->first();

        return $worst['stage'] ?? null;
    }

    /**
     * Replies to the bot's first message after the entry and to the
     * presentation: who got it, who wrote after it, who has not yet.
     *
     * @return array{rows: list<array<string, mixed>>, replied_without_plan: int}
     */
    public function responses(): array
    {
        $row = function (string $key, string $label, string $received, string $replied) {
            $got = $this->group('stage:'.$received)->count();
            $answered = $this->group('stage:'.$replied)->count();

            return ['key' => $key, 'label' => $label, 'received' => $got, 'replied' => $answered, 'not_replied' => $got - $answered, 'rate' => self::rate($answered, $got),
                'replied_group' => 'stage:'.$replied, 'not_replied_group' => 'lost:'.$replied]
                + $this->presentationSplit($received === 'presentacion' ? 'stage:presentacion' : null);
        };

        return [
            'rows' => [
                $row('inicial', 'Mensaje inicial', 'mensaje_inicial', 'respondieron_inicial'),
                $row('presentacion', 'Presentación comercial', 'presentacion', 'respondieron_presentacion'),
            ],
            'replied_without_plan' => $this->group('lost:plan')->count(),
        ];
    }

    /**
     * Where the prospects came from: the store's new conversations (a
     * conversation has no product when it starts) and, for entries recorded
     * since the instrumentation, Meta's Click-to-WhatsApp referral. Ad clicks
     * are not known: no Meta Ads source is connected.
     *
     * @return array<string, mixed>
     */
    public function acquisition(): array
    {
        $instrumented = $this->prospects->filter(fn (ConversionProspect $p) => $p->instrumented);

        return [
            'conversations' => $this->conversationsStarted,
            'prospects' => $this->prospects->count(),
            'from_ads' => $instrumented->where('referralSourceType', 'ad')->count(),
            'from_posts' => $instrumented->where('referralSourceType', 'post')->count(),
            'without_referral' => $instrumented->filter(fn (ConversionProspect $p) => $p->referralSourceType === null)->count(),
            'not_instrumented' => $this->prospects->count() - $instrumented->count(),
            'top_ads' => $instrumented->where('referralSourceType', 'ad')->countBy('referralSourceId')->sortDesc()->take(5)->all(),
        ];
    }

    /**
     * Both conversion rates. Observed: confirmed payments so far among the
     * prospects exposed to the offer, with those still in process apart (not
     * counted as lost). Validated: the windowed cohort rate of summary().
     *
     * @return array<string, mixed>
     */
    public function conversion(): array
    {
        $exposed = $this->prospects->filter(fn (ConversionProspect $p) => $p->exposed());
        $paid = $exposed->filter(fn (ConversionProspect $p) => $p->paidObserved)->count();
        $open = $exposed->reject(fn (ConversionProspect $p) => $p->paidObserved);
        $inactive = $open->filter(fn (ConversionProspect $p) => $p->currentState($this->now, self::inactiveHours()) === ConversionProspect::STATE_INACTIVE)->count();
        $summary = $this->summary();

        return [
            'exposed' => $exposed->count(),
            'paid' => $paid,
            'rate' => self::rate($paid, $exposed->count()),
            'in_process' => $open->count() - $inactive,
            'without_activity' => $inactive,
            'small_sample' => $exposed->count() < self::smallSample(),
            'validated_paid' => $summary['pagos_confirmados_7d'],
            'validated_rate' => $summary['conversion_general_pct'],
            'validated_complete' => $this->isComplete(),
        ];
    }

    /** @return array<string, int> each current state (ConversionProspect::STATES) and its prospects */
    public function currentStates(): array
    {
        $counts = array_fill_keys(ConversionProspect::STATES, 0);

        foreach ($this->prospects as $prospect) {
            $counts[$prospect->currentState($this->now, self::inactiveHours())]++;
        }

        return $counts;
    }

    /**
     * The period by local day of entry, empty days included, as observed so
     * far: a presentation of the same numbers, no window and no maturity.
     *
     * @return list<array{key: string, prospects: int, exposed: int, plans: int, receipts: int, paid: int, conversion: float|null}>
     */
    public function daily(string $timezone): array
    {
        $rows = [];

        for ($day = $this->filter->from->setTimezone($timezone)->startOfDay(); $day->utc()->lt($this->filter->to); $day = $day->addDay()) {
            $from = $day->utc();
            $to = $day->addDay()->utc();
            $in = $this->prospects->filter(fn (ConversionProspect $p) => $p->enteredAt->gte($from) && $p->enteredAt->lt($to));
            $exposed = $in->filter(fn (ConversionProspect $p) => $p->exposed())->count();
            $paid = $in->filter(fn (ConversionProspect $p) => $p->paidObserved && $p->exposed())->count();

            $rows[] = [
                'key' => $day->toDateString(),
                'prospects' => $in->count(),
                'exposed' => $exposed,
                'plans' => $in->filter(fn (ConversionProspect $p) => $p->planObserved)->count(),
                'receipts' => $in->filter(fn (ConversionProspect $p) => $p->receiptObserved)->count(),
                'paid' => $in->filter(fn (ConversionProspect $p) => $p->paidObserved)->count(),
                'conversion' => self::rate($paid, $exposed),
            ];
        }

        return $rows;
    }

    /**
     * The prospects behind a number: "stage:<key>" reached it, "lost:<key>"
     * reached the stage before and not this one, "state:<state>" are in that
     * state now, "exposed" saw the offer.
     *
     * @return Collection<int, ConversionProspect>
     */
    public function group(string $group): Collection
    {
        [$kind, $key] = array_pad(explode(':', $group, 2), 2, '');
        $known = isset(self::STAGES[$key]);
        $base = $known ? self::baseStage($key) : null;

        return $this->prospects->filter(fn (ConversionProspect $p) => match ($kind) {
            'stage' => $known && self::reached($p, $key),
            'lost' => $base !== null && self::reached($p, $base) && ! self::reached($p, $key),
            'state' => $p->currentState($this->now, self::inactiveHours()) === $key,
            'exposed' => $p->exposed(),
            default => false,
        })->values();
    }

    /**
     * A group's presentations, recorded and deduced; nulls for any other group.
     *
     * @return array{recorded: int|null, deduced: int|null}
     */
    private function presentationSplit(?string $group): array
    {
        if ($group === null) {
            return ['recorded' => null, 'deduced' => null];
        }

        $people = $this->group($group);
        $deduced = $people->filter(fn (ConversionProspect $p) => $p->presentationDeduced)->count();

        return ['recorded' => $people->count() - $deduced, 'deduced' => $deduced];
    }

    /** What a group() is, in words. */
    public static function groupLabel(string $group): string
    {
        [$kind, $key] = array_pad(explode(':', $group, 2), 2, '');

        return match ($kind) {
            'stage' => self::STAGES[$key][0] ?? $group,
            'lost' => isset(self::STAGES[$key]) ? 'No avanzaron a: '.mb_strtolower(self::STAGES[$key][0]) : $group,
            'state' => self::STATE_LABELS[$key] ?? $group,
            'exposed' => 'Expuestos a la oferta',
            default => $group,
        };
    }

    public static function inactiveHours(): int
    {
        return max(1, (int) config('botinker.conversion_metrics.inactive_after_hours', 24));
    }

    public static function smallSample(): int
    {
        return max(0, (int) config('botinker.conversion_metrics.small_sample', 30));
    }

    /** The last stage of the journey the prospect reached. */
    public static function furthestStage(ConversionProspect $p): string
    {
        return collect(array_reverse(array_keys(self::STAGES)))->first(fn (string $stage) => self::reached($p, $stage));
    }

    /** The stage a stage's share and losses are measured against: null for the first. */
    private static function baseStage(string $stage): ?string
    {
        if (isset(self::BASE_STAGES[$stage])) {
            return self::BASE_STAGES[$stage];
        }

        $stages = array_keys(self::STAGES);
        $position = array_search($stage, $stages, true);

        return $position === false || $position === 0 ? null : $stages[$position - 1];
    }

    private static function reached(ConversionProspect $p, string $stage): bool
    {
        return match ($stage) {
            'prospectos' => true,
            'mensaje_inicial' => $p->initialAt !== null,
            'respondieron_inicial' => $p->repliedInitial,
            'presentacion' => $p->presentationAt !== null,
            'respondieron_presentacion' => $p->repliedPresentation,
            'plan' => $p->planObserved,
            'comprobante' => $p->receiptObserved,
            'pago' => $p->paidObserved,
            default => false,
        };
    }

    /** MariaDB's ROUND(100 * a / b, 2): the division keeps 4 decimals first. Null without a base. */
    public static function rate(int $part, int $base): ?float
    {
        return $base === 0 ? null : round(round(100 * $part / $base, 4), 2);
    }
}
