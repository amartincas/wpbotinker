<?php

namespace App\Filament\Widgets\Conversion;

use App\Filament\Pages\ConversionDashboard;
use Carbon\CarbonImmutable;
use Filament\Widgets\ChartWidget;

/**
 * The period over time: day by day when it spans several days, the day's
 * own numbers when it is one. Only a presentation: nothing is computed here.
 */
class ConversionDailyChart extends ChartWidget
{
    use ReadsConversionReport;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $heading = 'Evolución en el período';

    public function getDescription(): ?string
    {
        if ($this->conversionReport() === null) {
            return $this->notMeasuredMessage();
        }

        return $this->singleDay()
            ? 'Resultados del día, por etapa.'
            : 'Por día de llegada: lo observado hasta ahora. Los días recientes todavía pueden avanzar.';
    }

    protected function getData(): array
    {
        $days = $this->days();

        if ($this->singleDay()) {
            $day = $days[0] ?? ['prospects' => 0, 'exposed' => 0, 'plans' => 0, 'receipts' => 0, 'paid' => 0];

            return [
                'datasets' => [['label' => 'Personas', 'data' => [$day['prospects'], $day['exposed'], $day['plans'], $day['receipts'], $day['paid']]]],
                'labels' => ['Prospectos nuevos', 'Expuestos a la oferta', 'Eligieron plan', 'Enviaron comprobante', 'Pagos confirmados'],
            ];
        }

        return [
            'datasets' => [
                ['label' => 'Prospectos nuevos', 'data' => array_column($days, 'prospects')],
                ['label' => 'Expuestos a la oferta', 'data' => array_column($days, 'exposed')],
                ['label' => 'Eligieron plan', 'data' => array_column($days, 'plans')],
                ['label' => 'Enviaron comprobante', 'data' => array_column($days, 'receipts')],
                ['label' => 'Pagos confirmados', 'data' => array_column($days, 'paid')],
                ['label' => 'Conversión comercial (%)', 'data' => array_map(fn (array $day) => $day['conversion'], $days), 'yAxisID' => 'rate'],
            ],
            'labels' => array_map(fn (array $day) => CarbonImmutable::parse($day['key'])->format('d/m'), $days),
        ];
    }

    protected function getType(): string
    {
        return $this->singleDay() ? 'bar' : 'line';
    }

    protected function getOptions(): array
    {
        return $this->singleDay()
            ? ['plugins' => ['legend' => ['display' => false]]]
            : ['scales' => ['y' => ['beginAtZero' => true], 'rate' => ['position' => 'right', 'beginAtZero' => true, 'max' => 100, 'grid' => ['drawOnChartArea' => false]]]];
    }

    /** @return list<array<string, mixed>> */
    private function days(): array
    {
        return $this->conversionReport()?->daily(ConversionDashboard::timezone()) ?? [];
    }

    private function singleDay(): bool
    {
        return count($this->days()) <= 1;
    }
}
