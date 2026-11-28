<?php

namespace App\Filament\Widgets\Conversion;

use App\Filament\Pages\ConversionDashboard;
use Carbon\CarbonImmutable;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class ConversionBlocksTable extends TableWidget
{
    use ReadsConversionReport;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Seguimiento cada 3 días')
            ->description('Por días de entrada. La conversión solo aparece cuando el bloque está maduro.')
            ->records(fn (): array => collect($this->conversionReport()?->blocks(ConversionDashboard::timezone()) ?? [])->keyBy('key')->all())
            ->columns([
                TextColumn::make('from')->label('Desde')->formatStateUsing(fn (string $state) => CarbonImmutable::parse($state)->format('d/m/Y')),
                TextColumn::make('to')->label('Hasta')->formatStateUsing(fn (string $state) => CarbonImmutable::parse($state)->format('d/m/Y')),
                TextColumn::make('prospects')->label('Prospectos'),
                TextColumn::make('plans')->label('Eligieron plan'),
                TextColumn::make('receipts')->label('Comprobantes'),
                TextColumn::make('paid')->label('Pagos confirmados'),
                TextColumn::make('conversion')->label('Conversión')
                    ->state(fn (array $record) => $record['mature'] ? self::percent($record['conversion']) : 'En maduración'),
            ])
            // Not measured: what is missing, as the KPIs and charts say it; measured and empty: the default text.
            ->emptyStateHeading(fn () => $this->conversionReport() === null ? $this->notMeasuredMessage() : null)
            ->paginated(false);
    }
}
