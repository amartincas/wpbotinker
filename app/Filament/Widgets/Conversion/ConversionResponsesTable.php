<?php

namespace App\Filament\Widgets\Conversion;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** Who wrote back after the bot's first message and after the presentation: unique people, never messages. */
class ConversionResponsesTable extends TableWidget
{
    use OpensProspectGroups;
    use ReadsConversionReport;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Respuesta de los prospectos')
            ->description(function () {
                $responses = $this->conversionReport()?->responses();

                return 'Mensaje inicial: la primera respuesta del bot después de la entrada. Presentación: la del producto. Responder no significa intención de compra.'
                    .($responses !== null ? ' Respondieron a la presentación y no eligieron plan: '.$responses['replied_without_plan'].'.' : '');
            })
            ->records(fn (): array => $this->rows())
            ->columns([
                TextColumn::make('label')->label('Mensaje')->weight('bold'),
                TextColumn::make('received')->label('Lo recibieron')->description(fn (array $record) => $record['detail'] ?: null),
                TextColumn::make('replied')->label('Respondieron'),
                TextColumn::make('not_replied')->label('Aún sin responder'),
                TextColumn::make('rate')->label('Tasa de respuesta'),
            ])
            ->recordActions([
                $this->groupAction('replied', 'Ver quiénes respondieron', 'heroicon-o-chat-bubble-left-ellipsis', fn (array $record) => $record['replied_group']),
                $this->groupAction('notReplied', 'Ver quiénes no respondieron', 'heroicon-o-clock', fn (array $record) => $record['not_replied_group']),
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

        return collect($report->responses()['rows'])->mapWithKeys(fn (array $row) => [$row['key'] => [
            'label' => $row['label'],
            'received' => $row['received'],
            'detail' => $row['recorded'] === null ? '' : "Registradas {$row['recorded']} · deducidas {$row['deduced']}",
            'replied' => $row['replied'],
            'not_replied' => $row['not_replied'],
            'rate' => self::percent($row['rate']),
            'replied_group' => $row['replied_group'],
            'not_replied_group' => $row['not_replied_group'],
        ]])->all();
    }
}
