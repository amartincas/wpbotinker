<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\Conversion\ConversionBlocksTable;
use App\Filament\Widgets\Conversion\ConversionDailyChart;
use App\Filament\Widgets\Conversion\ConversionFunnelChart;
use App\Filament\Widgets\Conversion\ConversionLossesTable;
use App\Filament\Widgets\Conversion\ConversionStats;
use App\Models\Store;
use App\Platform\Commerce\ConversionCsv;
use App\Platform\Commerce\ConversionFilter;
use App\Platform\Commerce\ConversionMetrics;
use App\Platform\Commerce\ConversionReport;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Conversion of one guided funnel product to confirmed payments, read from
 * ConversionMetrics: every number comes from there, never from a widget.
 */
class ConversionDashboard extends BaseDashboard
{
    use HasFiltersForm;

    protected static string $routePath = 'conversion';

    protected static ?string $title = 'Conversión comercial';

    protected static ?string $navigationLabel = 'Conversión comercial';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-funnel';

    protected static ?int $navigationSort = -1;

    public const LOSS_LABELS = [
        ConversionReport::LOSS_NO_REPLY => 'No respondieron',
        ConversionReport::LOSS_NO_PLAN => 'Respondieron, sin plan',
        ConversionReport::LOSS_NO_RECEIPT => 'Eligieron plan, sin comprobante',
        ConversionReport::LOSS_NOT_CONFIRMED => 'Comprobante sin pago confirmado',
    ];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && ($user->is_super_admin || $user->store_id !== null);
    }

    public function filtersForm(Schema $schema): Schema
    {
        $metrics = app(ConversionMetrics::class);
        $today = CarbonImmutable::now(self::timezone())->toDateString();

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
            DatePicker::make('from')
                ->label('Entradas desde')
                ->default(CarbonImmutable::parse($today)->subDays(13)->toDateString()),
            DatePicker::make('until')
                ->label('Entradas hasta (incluido)')
                ->default($today),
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
            Select::make('loss')
                ->label('Pérdidas a investigar')
                ->options(self::LOSS_LABELS)
                ->default(ConversionReport::LOSS_NO_RECEIPT)
                ->selectablePlaceholder(false),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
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
            ConversionFunnelChart::class,
            ConversionDailyChart::class,
            ConversionBlocksTable::class,
            ConversionLossesTable::class,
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
        return match (true) {
            self::storeId($state['store_id'] ?? null) === null => 'Elige una tienda.',
            blank($state['product_id'] ?? null) => 'Elige un producto.',
            blank($state['from'] ?? null) => 'Falta la fecha «Entradas desde».',
            blank($state['until'] ?? null) => 'Falta la fecha «Entradas hasta (incluido)».',
            default => null,
        };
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

        try {
            return ConversionFilter::forLocalDays(
                storeId: $store,
                productId: $product,
                firstDay: (string) ($state['from'] ?? ''),
                lastDay: (string) ($state['until'] ?? ''),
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
