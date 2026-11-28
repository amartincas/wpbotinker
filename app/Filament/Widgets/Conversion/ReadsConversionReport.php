<?php

namespace App\Filament\Widgets\Conversion;

use App\Filament\Pages\ConversionDashboard;
use App\Platform\Commerce\ConversionMetrics;
use App\Platform\Commerce\ConversionReport;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/**
 * The page's conversion report, read once per request: the widgets only
 * present it.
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

    /** Why nothing is measured: the filter still missing, or a product this user cannot measure. */
    protected function notMeasuredMessage(): string
    {
        return ConversionDashboard::missingFilter($this->pageFilters) ?? 'Elige un producto de la tienda con embudo guiado.';
    }

    /** When an immature period's numbers become final. */
    protected function finalFrom(ConversionReport $report): string
    {
        return $report->filter->to->addDays(ConversionMetrics::MATURITY_DAYS)->setTimezone(ConversionDashboard::timezone())->format('d/m/Y H:i');
    }

    protected static function percent(?float $value): string
    {
        return $value === null ? '—' : number_format($value, 2, ',', '.').' %';
    }
}
