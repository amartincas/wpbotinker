<?php

namespace App\Filament\Widgets\Conversion;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** The commercial funnel, stage by stage, with the biggest loss marked and the people behind each number. */
class ConversionJourneyTable extends TableWidget
{
    use OpensProspectGroups;
    use ReadsConversionReport;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Conversión comercial: embudo')
            ->description(function () {
                $report = $this->conversionReport();
                $worst = $report?->biggestLoss();

                return $worst === null
                    ? 'Cuántas personas llegan a cada etapa. Responder es un hito de interacción, no un paso obligatorio de compra.'
                    : 'La mayor pérdida está antes de «'.collect($report->journey())->firstWhere('stage', $worst)['label'].'». Responder es un hito de interacción, no un paso obligatorio de compra.';
            })
            ->records(fn (): array => $this->rows())
            ->columns([
                TextColumn::make('area')->label('Área'),
                TextColumn::make('label')->label('Etapa')->weight('bold'),
                TextColumn::make('count')->label('Personas')->description(fn (array $record) => $record['detail'] ?: null),
                TextColumn::make('of_total')->label('% del total'),
                TextColumn::make('of_previous')->label('% de la etapa anterior')->description(fn (array $record) => $record['base'] ?: null),
                TextColumn::make('lost')->label('No avanzaron')
                    ->color(fn (array $record) => $record['worst'] ? 'danger' : null)
                    ->weight(fn (array $record) => $record['worst'] ? 'bold' : null),
            ])
            ->recordActions([
                $this->groupAction('show', 'Ver', 'heroicon-o-users', fn (array $record) => 'stage:'.$record['stage']),
                $this->groupAction('lost', 'Ver quiénes no avanzaron', 'heroicon-o-arrow-trending-down', fn (array $record) => 'lost:'.$record['stage'])
                    ->visible(fn (array $record) => (int) $record['lost_count'] > 0),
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

        $worst = $report->biggestLoss();

        return collect($report->journey())->mapWithKeys(fn (array $row) => [$row['stage'] => [
            'stage' => $row['stage'],
            'area' => $row['area'] === 'adquisicion' ? 'Adquisición' : 'Conversión comercial',
            'label' => $row['label'],
            'count' => $row['count'],
            'detail' => $row['recorded'] === null ? '' : "Registradas {$row['recorded']} · deducidas {$row['deduced']}",
            'of_total' => self::percent($row['of_total']),
            'of_previous' => self::percent($row['of_previous']),
            // Measured against another stage than the row above: which one.
            'base' => $row['base'] === null ? '' : 'De «'.$row['base'].'»',
            'lost' => $row['lost'] === null ? '—' : $row['lost'].' ('.self::percent($row['lost_pct']).')',
            'lost_count' => $row['lost'] ?? 0,
            'worst' => $row['stage'] === $worst,
        ]])->all();
    }
}
