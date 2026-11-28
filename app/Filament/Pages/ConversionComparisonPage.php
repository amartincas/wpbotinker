<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\Conversion\ConversionComparisonTable;
use App\Models\CommercialExperiment;
use App\Models\Store;
use App\Platform\Commerce\ConversionComparison;
use App\Platform\Commerce\ConversionCsv;
use App\Platform\Commerce\ConversionExperiments;
use App\Platform\Commerce\ConversionFilter;
use App\Platform\Commerce\ConversionMetrics;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Two cohorts of one guided funnel product side by side: a registered
 * experiment against its baseline, two periods, or two versions in the same
 * period. Every number comes from ConversionComparison.
 */
class ConversionComparisonPage extends BaseDashboard
{
    use HasFiltersForm;

    protected static string $routePath = 'conversion/comparar';

    protected static ?string $title = 'Comparar conversión';

    protected static ?string $navigationLabel = 'Comparar conversión';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-scale';

    protected static ?int $navigationSort = 0;

    public const MODE_EXPERIMENT = 'experimento';

    public const MODE_PERIODS = 'periodos';

    public const MODE_VERSIONS = 'versiones';

    public static function canAccess(): bool
    {
        return ConversionDashboard::canAccess();
    }

    public function filtersForm(Schema $schema): Schema
    {
        $metrics = app(ConversionMetrics::class);
        $store = fn (Get $get) => ConversionDashboard::storeId($get('store_id'));
        $mode = fn (string ...$modes) => fn (Get $get) => in_array($get('mode'), $modes, true);

        return $schema->components([
            Select::make('store_id')->label('Tienda')
                ->options(fn () => Store::orderBy('name')->pluck('name', 'id')->all())
                ->visible(fn () => (bool) Auth::user()?->is_super_admin)->live(),
            Select::make('product_id')->label('Producto')->placeholder('Elige un producto')
                ->options(fn (Get $get) => ($id = $store($get)) ? $metrics->products($id) : [])->live(),
            Select::make('mode')->label('Comparar')
                ->options([self::MODE_EXPERIMENT => 'Experimento contra su línea base', self::MODE_PERIODS => 'Dos períodos', self::MODE_VERSIONS => 'Dos versiones del embudo'])
                ->default(self::MODE_EXPERIMENT)->selectablePlaceholder(false)->live(),
            Select::make('experiment_id')->label('Experimento')->placeholder('Elige un experimento')
                ->options(fn (Get $get) => ($id = $store($get)) && $get('product_id')
                    ? CommercialExperiment::where('store_id', $id)->whereHas('products', fn ($q) => $q->whereKey((int) $get('product_id')))->orderByDesc('started_at')->pluck('name', 'id')->all()
                    : [])
                ->visible($mode(self::MODE_EXPERIMENT)),
            DatePicker::make('a_from')->label('A: entradas desde')->visible($mode(self::MODE_PERIODS, self::MODE_VERSIONS)),
            DatePicker::make('a_until')->label('A: entradas hasta (incluido)')->visible($mode(self::MODE_PERIODS, self::MODE_VERSIONS)),
            DatePicker::make('b_from')->label('B: entradas desde')->visible($mode(self::MODE_PERIODS)),
            DatePicker::make('b_until')->label('B: entradas hasta (incluido)')->visible($mode(self::MODE_PERIODS)),
            Select::make('version_a')->label('Versión A')->placeholder('Elige una versión')
                ->options(fn (Get $get) => ($id = $store($get)) && $get('product_id') ? $metrics->versions($id, (int) $get('product_id'), ConversionDashboard::timezone()) : [])
                ->visible($mode(self::MODE_VERSIONS)),
            Select::make('version_b')->label('Versión B')->placeholder('Elige una versión')
                ->options(fn (Get $get) => ($id = $store($get)) && $get('product_id') ? $metrics->versions($id, (int) $get('product_id'), ConversionDashboard::timezone()) : [])
                ->visible($mode(self::MODE_VERSIONS)),
        ]);
    }

    public function getWidgets(): array
    {
        return [ConversionComparisonTable::class];
    }

    public function getColumns(): int|array
    {
        return 1;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportComparison')
                ->label('Exportar comparación (CSV)')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn () => $this->download()),
        ];
    }

    private function download(): ?StreamedResponse
    {
        $cohorts = self::cohorts($this->filters);

        if (is_string($cohorts)) {
            Notification::make()->warning()->title($cohorts)->send();

            return null;
        }

        $content = app(ConversionCsv::class)->comparison(app(ConversionComparison::class)->compare($cohorts['a'], $cohorts['b']), $cohorts['label_a'], $cohorts['label_b']);

        return response()->streamDownload(fn () => print ($content), "conversion-comparacion-producto-{$cohorts['a']->productId}-".now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * The two cohorts the filters describe, or what is still missing.
     *
     * @return array{a: ConversionFilter, b: ConversionFilter, label_a: string, label_b: string, experiment: CommercialExperiment|null}|string
     */
    public static function cohorts(?array $state): array|string
    {
        $store = ConversionDashboard::storeId($state['store_id'] ?? null);
        $product = (int) ($state['product_id'] ?? 0);
        $internal = (array) config('botinker.conversion_metrics.internal_phones', []);
        $timezone = ConversionDashboard::timezone();

        if ($store === null) {
            return 'Elige una tienda.';
        }

        if (! array_key_exists($product, app(ConversionMetrics::class)->products($store))) {
            return 'Elige un producto de la tienda con embudo guiado.';
        }

        $days = function (string $from, string $until, ?int $version = null) use ($state, $store, $product, $timezone, $internal): ConversionFilter|string {
            if (blank($state[$from] ?? null) || blank($state[$until] ?? null)) {
                return 'Faltan las fechas del período.';
            }

            try {
                return ConversionFilter::forLocalDays($store, $product, (string) $state[$from], (string) $state[$until], $timezone, $version, null, $internal);
            } catch (Throwable) {
                return 'Las fechas del período no son válidas.';
            }
        };

        switch ($state['mode'] ?? self::MODE_EXPERIMENT) {
            case self::MODE_PERIODS:
                $a = $days('a_from', 'a_until');
                $b = $days('b_from', 'b_until');

                return is_string($a) ? $a : (is_string($b) ? $b : ['a' => $a, 'b' => $b, 'label_a' => 'Período A', 'label_b' => 'Período B', 'experiment' => null]);

            case self::MODE_VERSIONS:
                if (blank($state['version_a'] ?? null) || blank($state['version_b'] ?? null)) {
                    return 'Elige las dos versiones.';
                }

                $a = $days('a_from', 'a_until', (int) $state['version_a']);
                $b = $days('a_from', 'a_until', (int) $state['version_b']);

                return is_string($a) ? $a : (is_string($b) ? $b : ['a' => $a, 'b' => $b, 'label_a' => "v{$state['version_a']}", 'label_b' => "v{$state['version_b']}", 'experiment' => null]);

            default:
                $experiment = CommercialExperiment::where('store_id', $store)->whereKey((int) ($state['experiment_id'] ?? 0))
                    ->whereHas('products', fn ($q) => $q->whereKey($product))->first();

                if ($experiment === null) {
                    return 'Elige un experimento de este producto.';
                }

                $cohorts = app(ConversionExperiments::class)->cohorts($experiment, $product, $internal);

                return ['a' => $cohorts['baseline'], 'b' => $cohorts['experiment'], 'label_a' => 'Línea base', 'label_b' => 'Experimento', 'experiment' => $experiment];
        }
    }
}
