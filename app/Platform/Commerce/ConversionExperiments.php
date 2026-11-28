<?php

namespace App\Platform\Commerce;

use App\Models\CommercialExperiment;
use Carbon\CarbonInterface;

/**
 * The rules of a commercial experiment and its two cohorts. A baseline ends
 * before the change and its windows are over by T0 (nobody of it sees the
 * change), the products are guided funnel products of the store, and a
 * product is in one running experiment at a time.
 */
class ConversionExperiments
{
    public function __construct(private readonly ConversionMetrics $metrics) {}

    /**
     * Why the experiment cannot be saved as it is, or null.
     *
     * @param  list<int>  $productIds
     */
    public function problem(int $storeId, array $productIds, ?CarbonInterface $baselineFrom, ?CarbonInterface $baselineTo, ?CarbonInterface $startedAt, string $status, ?int $ignoreId = null): ?string
    {
        $guided = $this->metrics->products($storeId);

        return match (true) {
            $productIds === [] => 'Elige al menos un producto.',
            array_diff($productIds, array_keys($guided)) !== [] => 'Solo productos de la tienda con embudo guiado.',
            $baselineFrom === null || $baselineTo === null || $startedAt === null => 'Indica la línea base y el inicio del experimento.',
            ! $baselineFrom->lt($baselineTo) => 'La línea base debe terminar después de empezar.',
            $startedAt->lt($baselineTo->copy()->addDays(ConversionMetrics::MATURITY_DAYS)) => 'El experimento debe empezar al menos 9 días después del fin de la línea base: así ninguna persona de la base ve el cambio dentro de su ventana.',
            $status === CommercialExperiment::STATUS_RUNNING && $this->overlaps($storeId, $productIds, $ignoreId) => 'Ya hay un experimento en curso con alguno de estos productos.',
            default => null,
        };
    }

    /**
     * The baseline and the experiment cohorts of one of its products.
     *
     * @param  list<string>  $internalPhones
     * @return array{baseline: ConversionFilter, experiment: ConversionFilter}
     */
    public function cohorts(CommercialExperiment $experiment, int $productId, array $internalPhones = []): array
    {
        $cohort = fn (CarbonInterface $from, CarbonInterface $to) => new ConversionFilter(
            storeId: $experiment->store_id,
            productId: $productId,
            from: $from->toImmutable()->utc(),
            to: $to->toImmutable()->utc(),
            internalPhones: $internalPhones,
        );

        return [
            'baseline' => $cohort($experiment->baseline_from, $experiment->baseline_to),
            'experiment' => $cohort($experiment->started_at, $experiment->captureEndsAt()),
        ];
    }

    /** @param  list<int>  $productIds */
    private function overlaps(int $storeId, array $productIds, ?int $ignoreId): bool
    {
        return CommercialExperiment::where('store_id', $storeId)
            ->where('status', CommercialExperiment::STATUS_RUNNING)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->whereHas('products', fn ($query) => $query->whereIn('products.id', $productIds))
            ->exists();
    }
}
