<?php

namespace App\Filament\Widgets\Conversion;

use App\Filament\Pages\ConversionComparisonPage;
use App\Filament\Pages\ConversionDashboard;
use App\Platform\Commerce\ConversionComparison;
use App\Platform\Commerce\ConversionMetrics;
use Carbon\CarbonImmutable;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\TableWidget;

class ConversionComparisonTable extends TableWidget
{
    use InteractsWithPageFilters;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    protected bool $comparisonRead = false;

    protected array|string|null $comparison = null;

    protected array|string|null $cohorts = null;

    public function table(Table $table): Table
    {
        return $table
            ->heading('Comparación')
            ->description(fn () => $this->description())
            ->records(fn (): array => is_array($this->comparison()) ? collect($this->comparison()['rows'])->keyBy('key')->all() : [])
            ->columns([
                TextColumn::make('label')->label('Indicador'),
                TextColumn::make('a')->label(fn () => is_array($this->cohorts()) ? $this->cohorts()['label_a'] : 'A')
                    ->state(fn (array $record) => self::value($record['a'], $record['kind'])),
                TextColumn::make('b')->label(fn () => is_array($this->cohorts()) ? $this->cohorts()['label_b'] : 'B')
                    ->state(fn (array $record) => self::value($record['b'], $record['kind'])),
                TextColumn::make('difference')->label('Diferencia (B − A)')
                    ->state(fn (array $record) => $record['difference'] === null ? '—' : ($record['kind'] === 'rate' ? number_format($record['difference'], 2, ',', '.').' pp' : (string) $record['difference'])),
            ])
            ->emptyStateHeading(fn () => is_string($this->cohorts()) ? $this->cohorts() : null)
            ->paginated(false);
    }

    private function description(): ?string
    {
        $comparison = $this->comparison();

        if (! is_array($comparison)) {
            return null;
        }

        $tz = ConversionDashboard::timezone();
        $side = fn (array $s, string $label) => $label.': '.$s['from']->setTimezone($tz)->format('d/m/Y').' – '.$s['to']->setTimezone($tz)->subSecond()->format('d/m/Y')
            .($s['complete'] ? ' (madura)' : ' (madura desde el '.$s['to']->addDays(ConversionMetrics::MATURITY_DAYS)->setTimezone($tz)->format('d/m/Y H:i').')');
        $cohorts = $this->cohorts();
        $parts = [$side($comparison['a'], $cohorts['label_a']), $side($comparison['b'], $cohorts['label_b'])];

        if ($cohorts['experiment'] !== null) {
            $parts[] = 'T0: '.CarbonImmutable::instance($cohorts['experiment']->started_at)->setTimezone($tz)->format('d/m/Y H:i');
        }

        $parts[] = $comparison['both_mature'] ? 'Las dos cohortes están maduras: la conversión es final.' : 'Alguna cohorte aún madura: no decidir todavía.';
        $parts[] = $comparison['volume_sufficient']
            ? 'Volumen: B tiene al menos tantos planes elegidos como A.'
            : 'Volumen insuficiente: B tiene menos planes elegidos que A; ampliar a 28 días o declarar no concluyente.';

        return implode(' · ', $parts);
    }

    private function cohorts(): array|string
    {
        return $this->cohorts ??= ConversionComparisonPage::cohorts($this->pageFilters);
    }

    private function comparison(): array|string
    {
        if (! $this->comparisonRead) {
            $cohorts = $this->cohorts();
            $this->comparison = is_string($cohorts) ? $cohorts : app(ConversionComparison::class)->compare($cohorts['a'], $cohorts['b']);
            $this->comparisonRead = true;
        }

        return $this->comparison;
    }

    private static function value(int|float|null $value, string $kind): string
    {
        return match (true) {
            $value === null => '—',
            $kind === 'rate' => number_format($value, 2, ',', '.').' %',
            default => (string) $value,
        };
    }
}
