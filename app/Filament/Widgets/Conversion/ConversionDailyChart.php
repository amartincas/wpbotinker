<?php

namespace App\Filament\Widgets\Conversion;

use App\Filament\Pages\ConversionDashboard;
use Carbon\CarbonImmutable;
use Filament\Widgets\ChartWidget;

class ConversionDailyChart extends ChartWidget
{
    use ReadsConversionReport;

    protected static bool $isDiscovered = false;

    protected ?string $heading = 'Evolución diaria por día de entrada';

    public function getDescription(): ?string
    {
        $report = $this->conversionReport();

        if ($report === null) {
            return $this->notMeasuredMessage();
        }

        $young = collect($report->daily(ConversionDashboard::timezone()))->firstWhere('mature', false);

        return $young === null
            ? 'Todos los días están maduros.'
            : 'Desde el '.CarbonImmutable::parse($young['from'])->format('d/m').' los días todavía maduran: sus pagos pueden aumentar.';
    }

    protected function getData(): array
    {
        $days = $this->conversionReport()?->daily(ConversionDashboard::timezone()) ?? [];

        return [
            'datasets' => [
                ['label' => 'Prospectos', 'data' => array_column($days, 'prospects')],
                ['label' => 'Eligieron plan', 'data' => array_column($days, 'plans')],
                ['label' => 'Enviaron comprobante', 'data' => array_column($days, 'receipts')],
                ['label' => 'Pagos confirmados', 'data' => array_column($days, 'paid')],
            ],
            'labels' => array_map(fn (array $day) => CarbonImmutable::parse($day['from'])->format('d/m'), $days),
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }
}
