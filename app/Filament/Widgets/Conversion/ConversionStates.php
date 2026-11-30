<?php

namespace App\Filament\Widgets\Conversion;

use App\Platform\Commerce\ConversionReport;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** Where the period's prospects stand now. Nobody is taken for lost only for not having written again. */
class ConversionStates extends TableWidget
{
    use OpensProspectGroups;
    use ReadsConversionReport;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Estado actual de los prospectos')
            ->description(fn () => 'Sin un pago en curso, «avanzando» escribió en las últimas '.ConversionReport::inactiveHours().' h y «sin actividad reciente» no: puede volver a escribir, no se da por perdido.')
            ->records(fn (): array => $this->rows())
            ->columns([
                TextColumn::make('label')->label('Estado')->weight('bold'),
                TextColumn::make('count')->label('Personas'),
            ])
            ->recordActions([
                $this->groupAction('show', 'Ver', 'heroicon-o-users', fn (array $record) => 'state:'.$record['state']),
            ])
            ->emptyStateHeading(fn () => $this->conversionReport() === null ? $this->notMeasuredMessage() : null)
            ->poll($this->getPollingInterval())
            ->paginated(false);
    }

    /** @return array<string, array<string, mixed>> */
    private function rows(): array
    {
        $report = $this->conversionReport();

        if ($report === null) {
            return [];
        }

        return collect($report->currentStates())->mapWithKeys(fn (int $count, string $state) => [$state => [
            'state' => $state,
            'label' => ConversionReport::STATE_LABELS[$state],
            'count' => $count,
        ]])->all();
    }
}
