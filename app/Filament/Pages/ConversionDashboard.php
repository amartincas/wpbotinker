<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\Conversion\ConversionAcquisition;
use App\Filament\Widgets\Conversion\ConversionDailyChart;
use App\Filament\Widgets\Conversion\ConversionFunnelChart;
use App\Filament\Widgets\Conversion\ConversionJourneyTable;
use App\Filament\Widgets\Conversion\ConversionProspectsTable;
use App\Filament\Widgets\Conversion\ConversionResponsesTable;
use App\Filament\Widgets\Conversion\ConversionStates;
use App\Filament\Widgets\Conversion\ConversionStats;
use App\Models\Store;
use App\Platform\Commerce\ConversionCsv;
use App\Platform\Commerce\ConversionFilter;
use App\Platform\Commerce\ConversionMetrics;
use App\Platform\Commerce\ConversionReport;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Monitoring of one guided funnel product, from the prospect's arrival to the
 * confirmed payment, for today, yesterday or a range of days: every number
 * comes from ConversionMetrics, never from a widget, and every widget reads
 * the same filter. Nothing waits for a period to end or a volume to show.
 */
class ConversionDashboard extends BaseDashboard
{
    use HasFiltersForm;

    protected static string $routePath = 'conversion';

    protected static ?string $title = 'Conversión comercial';

    protected static ?string $navigationLabel = 'Conversión comercial';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-funnel';

    protected static ?int $navigationSort = -1;

    public const PERIOD_LABELS = [
        ConversionFilter::PERIOD_TODAY => 'Hoy',
        ConversionFilter::PERIOD_YESTERDAY => 'Ayer',
        ConversionFilter::PERIOD_RANGE => 'Rango personalizado',
    ];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && ($user->is_super_admin || $user->store_id !== null);
    }

    public function filtersForm(Schema $schema): Schema
    {
        $metrics = app(ConversionMetrics::class);
        $range = fn (Get $get) => $get('period') === ConversionFilter::PERIOD_RANGE;

        return $schema->components([
            Select::make('store_id')
                ->label('Tienda')
                ->options(fn () => Store::orderBy('name')->pluck('name', 'id')->all())
                ->visible(fn () => (bool) Auth::user()?->is_super_admin)
                ->live(),
            Select::make('product_id')
                ->label('Producto')
                ->placeholder('Elige un producto')
                ->options(fn (Get $get) => ($store = self::storeId($get('store_id'))) ? $metrics->products($store) : [])
                ->live(),
            Select::make('period')
                ->label('Período')
                ->options(self::PERIOD_LABELS)
                ->default(ConversionFilter::PERIOD_TODAY)
                ->selectablePlaceholder(false)
                ->live(),
            DatePicker::make('from')
                ->label('Desde')
                ->visible($range),
            DatePicker::make('until')
                ->label('Hasta (incluido)')
                ->visible($range),
            Section::make('Filtros avanzados')
                ->collapsed()
                ->columnSpanFull()
                ->columns(2)
                ->schema([
                    Select::make('version')
                        ->label('Versión del embudo en la entrada')
                        ->placeholder('Todas')
                        ->options(fn (Get $get) => ($store = self::storeId($get('store_id'))) && $get('product_id')
                            ? $metrics->versions($store, (int) $get('product_id'), self::timezone())
                            : []),
                    Select::make('entry_type')
                        ->label('Prospectos')
                        ->placeholder('Todos')
                        ->options([ConversionFilter::ENTRY_NEW => 'Nuevos', ConversionFilter::ENTRY_PREVIOUS_CONTACT => 'Con contacto previo']),
                ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh')
                ->label('Actualizar')
                ->icon('heroicon-o-arrow-path')
                ->action(function () {
                    if (($filter = self::filter($this->filters)) !== null) {
                        app(ConversionMetrics::class)->forget($filter);
                    }

                    $this->dispatch('conversion-refresh');
                }),
            Action::make('exportSummary')
                ->label('Exportar resumen (CSV)')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn () => $this->download('resumen', fn (ConversionReport $report) => app(ConversionCsv::class)->summary($report))),
            Action::make('exportProspects')
                ->label('Exportar prospectos (CSV)')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn () => $this->download('prospectos', fn (ConversionReport $report) => app(ConversionCsv::class)->prospects($report, self::timezone()))),
        ];
    }

    /** The report the filters describe, as a CSV download; nothing measured while a filter is missing. */
    private function download(string $name, callable $csv): ?StreamedResponse
    {
        $filter = self::filter($this->filters);

        if ($filter === null) {
            Notification::make()->warning()->title(self::missingFilter($this->filters) ?? 'Elige un producto de la tienda con embudo guiado.')->send();

            return null;
        }

        $content = $csv(app(ConversionMetrics::class)->cachedReport($filter));

        return response()->streamDownload(fn () => print ($content), "conversion-{$name}-producto-{$filter->productId}-".now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function getWidgets(): array
    {
        return [
            ConversionStats::class,
            ConversionAcquisition::class,
            ConversionJourneyTable::class,
            ConversionFunnelChart::class,
            ConversionResponsesTable::class,
            ConversionStates::class,
            ConversionDailyChart::class,
            ConversionProspectsTable::class,
        ];
    }

    public function getColumns(): int|array
    {
        return 2;
    }

    /** The store measured: the operator's own; for a super admin, the one chosen. */
    public static function storeId(mixed $chosen): ?int
    {
        $user = Auth::user();

        if ($user === null) {
            return null;
        }

        return $user->is_super_admin ? ((int) $chosen ?: null) : $user->store_id;
    }

    /** The first filter still missing to measure, as the page shows it; null when none is. */
    public static function missingFilter(?array $state): ?string
    {
        // Only a range needs dates: today and yesterday are read from the clock.
        $range = self::period($state) === ConversionFilter::PERIOD_RANGE;

        return match (true) {
            self::storeId($state['store_id'] ?? null) === null => 'Elige una tienda.',
            blank($state['product_id'] ?? null) => 'Elige un producto.',
            $range && blank($state['from'] ?? null) => 'Falta la fecha «Desde».',
            $range && blank($state['until'] ?? null) => 'Falta la fecha «Hasta (incluido)».',
            default => null,
        };
    }

    /** The period chosen; a state with no period but dates is a range. */
    public static function period(?array $state): string
    {
        $period = (string) ($state['period'] ?? '');

        return array_key_exists($period, self::PERIOD_LABELS) ? $period : ConversionFilter::PERIOD_RANGE;
    }

    public static function timezone(): string
    {
        return (string) config('botinker.display_timezone', 'America/Bogota');
    }

    /**
     * The filter the page's state describes, or null while it is not a
     * measurable one (no product, a product of another store, wrong dates).
     */
    public static function filter(?array $state): ?ConversionFilter
    {
        $store = self::storeId($state['store_id'] ?? null);
        $product = (int) ($state['product_id'] ?? 0);

        // A missing date is never read as today: nothing is measured until both are set.
        if (self::missingFilter($state) !== null || ! array_key_exists($product, app(ConversionMetrics::class)->products($store))) {
            return null;
        }

        $days = ConversionFilter::periodDays(self::period($state), $state['from'] ?? null, $state['until'] ?? null, self::timezone());

        if ($days === null) {
            return null;
        }

        try {
            return ConversionFilter::forLocalDays(
                storeId: $store,
                productId: $product,
                firstDay: $days[0],
                lastDay: $days[1],
                timezone: self::timezone(),
                version: filled($state['version'] ?? null) ? (int) $state['version'] : null,
                entryType: filled($state['entry_type'] ?? null) ? (string) $state['entry_type'] : null,
                internalPhones: (array) config('botinker.conversion_metrics.internal_phones', []),
            );
        } catch (Throwable) {
            return null;
        }
    }
}
