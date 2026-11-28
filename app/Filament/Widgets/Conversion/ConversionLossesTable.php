<?php

namespace App\Filament\Widgets\Conversion;

use App\Filament\Pages\ConversionDashboard;
use App\Platform\Commerce\ConversionFilter;
use App\Platform\Commerce\ConversionMetrics;
use App\Platform\Commerce\ConversionProspect;
use App\Platform\Commerce\ConversionReport;
use Filament\Actions\Action;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Pagination\LengthAwarePaginator;

class ConversionLossesTable extends TableWidget
{
    use ReadsConversionReport;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    private const ENTRY_LABELS = [
        ConversionFilter::ENTRY_NEW => 'Nuevo',
        ConversionFilter::ENTRY_PREVIOUS_CONTACT => 'Contacto previo',
        ConversionFilter::ENTRY_AMBIGUOUS => 'Ambiguo',
        ConversionFilter::ENTRY_NO_MESSAGE => 'Sin mensaje',
    ];

    private const STATUS_LABELS = [
        ConversionProspect::PAID_7D => 'Pago confirmado',
        ConversionProspect::PAID_RECEIPT_7_9D => 'Confirmado, comprobante días 7-9',
        ConversionProspect::PAID_AFTER_9D => 'Confirmado después del día 9',
        ConversionProspect::IN_REVIEW => 'En revisión',
        ConversionProspect::NOT_REFLECTED => 'No reflejado',
        ConversionProspect::REJECTED => 'Rechazado',
        ConversionProspect::NOT_PAID => 'Sin pago confirmado',
    ];

    public function table(Table $table): Table
    {
        return $table
            ->heading(fn () => 'Pérdidas: '.ConversionDashboard::LOSS_LABELS[$this->loss()])
            ->description('Personas detenidas en esa etapa. Una que aún madura puede seguir avanzando.')
            ->records(function (int $page, int $recordsPerPage): LengthAwarePaginator {
                $rows = $this->rows();

                return new LengthAwarePaginator(array_slice($rows, ($page - 1) * $recordsPerPage, $recordsPerPage, true), count($rows), $recordsPerPage, $page);
            })
            ->columns([
                TextColumn::make('phone')->label('Teléfono'),
                TextColumn::make('entered')->label('Entrada'),
                TextColumn::make('version')->label('Versión'),
                TextColumn::make('entry')->label('Tipo de prospecto'),
                TextColumn::make('status')->label('Estado del pago'),
                IconColumn::make('mature')->label('Madura')->boolean(),
            ])
            ->recordActions([
                Action::make('conversation')
                    ->label('Ver conversación')
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->modalHeading(fn (array $record) => 'Conversación con '.$record['phone'])
                    ->modalContent(fn (array $record) => view('filament.components.chat-history', [
                        'record' => true,
                        'messages' => ($report = $this->conversionReport())
                            ? app(ConversionMetrics::class)->conversation($report->filter->storeId, $record['phone'])
                            : collect(),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar'),
            ])
            // Not measured: what is missing, as the KPIs and charts say it; measured and empty: the default text.
            ->emptyStateHeading(fn () => $this->conversionReport() === null ? $this->notMeasuredMessage() : null)
            ->paginated([10, 25, 50]);
    }

    private function loss(): string
    {
        $loss = $this->pageFilters['loss'] ?? null;

        return array_key_exists((string) $loss, ConversionDashboard::LOSS_LABELS) ? $loss : ConversionReport::LOSS_NO_RECEIPT;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function rows(): array
    {
        $report = $this->conversionReport();

        if ($report === null) {
            return [];
        }

        return $report->lostAt($this->loss())
            ->sortByDesc(fn (ConversionProspect $p) => $p->enteredAt->getTimestamp())
            ->mapWithKeys(fn (ConversionProspect $p) => [$p->phone => [
                'phone' => $p->phone,
                'entered' => $p->enteredAt->setTimezone(ConversionDashboard::timezone())->format('d/m/Y H:i'),
                'version' => $p->version !== null ? "v{$p->version}" : '—',
                'entry' => self::ENTRY_LABELS[$p->entryType] ?? $p->entryType,
                'status' => self::STATUS_LABELS[$p->status()] ?? $p->status(),
                'mature' => $p->isMature($report->now),
            ]])
            ->all();
    }
}
