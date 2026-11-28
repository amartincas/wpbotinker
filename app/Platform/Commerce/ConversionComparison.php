<?php

namespace App\Platform\Commerce;

use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Two cohorts of the same product side by side: a baseline and an
 * experiment, two periods or two versions. Both are measured as the
 * dashboard measures one; nothing is decided here, the rules' readings are
 * only shown (maturity, traffic control, volume).
 */
class ConversionComparison
{
    public function __construct(private readonly ConversionMetrics $metrics) {}

    /**
     * @return array{a: array<string, mixed>, b: array<string, mixed>, rows: list<array<string, mixed>>, both_mature: bool, volume_sufficient: bool}
     */
    public function compare(ConversionFilter $a, ConversionFilter $b, ?CarbonInterface $now = null): array
    {
        if ($a->storeId !== $b->storeId || $a->productId !== $b->productId) {
            throw new InvalidArgumentException('Two cohorts are compared only for the same product of the same store.');
        }

        $sideA = $this->side($this->metrics->report($a, $now));
        $sideB = $this->side($this->metrics->report($b, $now));

        return [
            'a' => $sideA,
            'b' => $sideB,
            'rows' => $this->rows($sideA, $sideB),
            'both_mature' => $sideA['complete'] && $sideB['complete'],
            // As many plans chosen as the first cohort: fewer is not enough volume to read the second one.
            'volume_sufficient' => $sideB['summary']['eligieron_plan_7d'] >= $sideA['summary']['eligieron_plan_7d'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function side(ConversionReport $report): array
    {
        $s = $report->summary();

        return [
            'summary' => $s,
            'complete' => $report->isComplete(),
            'from' => $report->filter->from,
            'to' => $report->filter->to,
            // The traffic control: the change comes after the plan, so this one should not move.
            'plan_rate' => ConversionReport::rate($s['eligieron_plan_7d'], $s['prospectos']),
            'receipt_per_plan' => ConversionReport::rate($s['enviaron_comprobante_7d'], $s['eligieron_plan_7d']),
            'paid_per_receipt' => ConversionReport::rate($s['pagos_confirmados_7d'], $s['enviaron_comprobante_7d']),
        ];
    }

    /**
     * @return list<array{key: string, label: string, a: int|float|null, b: int|float|null, difference: int|float|null, kind: string}>
     */
    private function rows(array $a, array $b): array
    {
        $rows = [
            ['conversion_general_pct', 'Conversión a pago confirmado (principal)', 'rate'],
            ['conversion_nuevos_pct', 'Conversión de prospectos nuevos', 'rate'],
            ['prospectos', 'Prospectos únicos', 'count'],
            ['pagos_confirmados_7d', 'Pagos confirmados (7 días)', 'count'],
            ['eligieron_plan_7d', 'Eligieron plan (7 días)', 'count'],
            ['enviaron_comprobante_7d', 'Enviaron comprobante (7 días)', 'count'],
            ['plan_rate', 'Control de tráfico: plan / prospectos', 'rate'],
            ['receipt_per_plan', 'Comprobante / plan elegido', 'rate'],
            ['paid_per_receipt', 'Pago confirmado / comprobante', 'rate'],
            ['principal_no_reflejado', 'No reflejados', 'count'],
            ['principal_rechazado', 'Rechazados', 'count'],
            ['principal_en_revision', 'En revisión', 'count'],
        ];

        return array_map(function (array $row) use ($a, $b) {
            [$key, $label, $kind] = $row;
            $valueA = $a[$key] ?? $a['summary'][$key] ?? null;
            $valueB = $b[$key] ?? $b['summary'][$key] ?? null;

            return [
                'key' => $key,
                'label' => $label,
                'a' => $valueA,
                'b' => $valueB,
                'difference' => $valueA === null || $valueB === null ? null : ($kind === 'rate' ? round($valueB - $valueA, 2) : $valueB - $valueA),
                'kind' => $kind,
            ];
        }, $rows);
    }
}
