<?php

namespace App\Filament\Widgets\Conversion;

use Filament\Widgets\ChartWidget;

/** The funnel's stages as bars: where the people drop at a glance. */
class ConversionFunnelChart extends ChartWidget
{
    use ReadsConversionReport;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $heading = 'Embudo comercial';

    public function getDescription(): ?string
    {
        return $this->conversionReport() === null ? $this->notMeasuredMessage() : 'Personas que llegaron a cada etapa en el período.';
    }

    protected function getData(): array
    {
        $journey = $this->conversionReport()?->journey() ?? [];

        return [
            'datasets' => [['label' => 'Personas', 'data' => array_column($journey, 'count')]],
            'labels' => array_column($journey, 'label'),
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getOptions(): array
    {
        return ['indexAxis' => 'y', 'plugins' => ['legend' => ['display' => false]]];
    }
}
