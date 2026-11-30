<?php

namespace App\Filament\Widgets\Conversion;

use App\Filament\Pages\ConversionDashboard;
use App\Platform\Commerce\ConversionMetrics;
use App\Platform\Commerce\ConversionReport;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Livewire\Attributes\On;

/**
 * The page's conversion report, read once per request: the widgets only
 * present it. Every widget re-reads it on the dashboard's refresh interval
 * and when the page's "Actualizar" asks for it.
 */
trait ReadsConversionReport
{
    use InteractsWithPageFilters;

    protected bool $conversionReportRead = false;

    protected ?ConversionReport $conversionReport = null;

    protected function conversionReport(): ?ConversionReport
    {
        if (! $this->conversionReportRead) {
            $filter = ConversionDashboard::filter($this->pageFilters);
            $this->conversionReport = $filter ? app(ConversionMetrics::class)->cachedReport($filter) : null;
            $this->conversionReportRead = true;
        }

        return $this->conversionReport;
    }

    /** The page's "Actualizar": the next read measures again (its cache was forgotten). */
    #[On('conversion-refresh')]
    public function refreshConversion(): void
    {
        $this->conversionReportRead = false;
    }

    protected function getPollingInterval(): ?string
    {
        return ConversionMetrics::refreshSeconds().'s';
    }

    /** Why nothing is measured: the filter still missing, or a product this user cannot measure. */
    protected function notMeasuredMessage(): string
    {
        return ConversionDashboard::missingFilter($this->pageFilters) ?? 'Elige un producto de la tienda con embudo guiado.';
    }

    /** When the validated cohort rate becomes final. */
    protected function finalFrom(ConversionReport $report): string
    {
        return $report->filter->to->addDays(ConversionMetrics::MATURITY_DAYS)->setTimezone(ConversionDashboard::timezone())->format('d/m/Y H:i');
    }

    protected static function percent(?float $value): string
    {
        return $value === null ? '—' : number_format($value, 2, ',', '.').' %';
    }
}
