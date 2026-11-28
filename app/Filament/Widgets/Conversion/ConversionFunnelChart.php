<?php

namespace App\Filament\Widgets\Conversion;

use Filament\Widgets\ChartWidget;

class ConversionFunnelChart extends ChartWidget
{
    use ReadsConversionReport;

    protected static bool $isDiscovered = false;

    protected ?string $heading = 'Embudo por etapa';

    public function getDescription(): ?string
    {
        $report = $this->conversionReport();

        if ($report === null) {
            return $this->notMeasuredMessage();
        }

        $rates = collect($report->funnel())->skip(1)
            ->map(fn (array $stage) => "{$stage['label']}: ".self::percent($stage['of_previous']).' de la etapa anterior')
            ->implode(' · ');

        return ($report->isComplete() ? 'Cohorte madura. ' : 'Observado: final desde el '.$this->finalFrom($report).'. ').$rates;
    }

    protected function getData(): array
    {
        $funnel = $this->conversionReport()?->funnel() ?? [];

        return [
            'datasets' => [['label' => 'Personas', 'data' => array_column($funnel, 'count')]],
            'labels' => array_map(fn (array $stage) => $stage['label'].' ('.self::percent($stage['of_prospects']).')', $funnel),
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
