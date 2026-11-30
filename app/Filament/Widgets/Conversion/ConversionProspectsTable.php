<?php

namespace App\Filament\Widgets\Conversion;

use App\Filament\Pages\ConversionDashboard;
use App\Platform\Commerce\ConversionMetrics;
use App\Platform\Commerce\ConversionProspect;
use App\Platform\Commerce\ConversionReport;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\On;

/**
 * The prospects behind a number of the dashboard (a stage, a loss, a
 * reply, a state): chosen from those widgets' "Ver", all of them by default,
 * each with its conversation.
 */
class ConversionProspectsTable extends TableWidget
{
    use ReadsConversionReport;

    protected static bool $isDiscovered = false;

    // Loaded with the page, never when scrolled into view: the other widgets'
    // «Ver» send it a group at any moment, also before the list is in view.
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    /** A ConversionReport::group(). */
    public string $group = 'stage:prospectos';

    private const PAYMENT_LABELS = [
        ConversionProspect::PAYMENT_CONFIRMED => 'Confirmado',
        ConversionProspect::PAYMENT_IN_REVIEW => 'Comprobante en revisión',
        ConversionProspect::PAYMENT_OPEN => 'Pendiente',
    ];

    #[On('conversion-group')]
    public function showGroup(string $group): void
    {
        $this->group = $group;

        // A group that arrives before the table is built (a lazy load still
        // pending) opens on its first page anyway: nothing to reset.
        if (isset($this->table)) {
            $this->resetPage();
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(fn () => 'Prospectos: '.ConversionReport::groupLabel($this->group))
            ->description('Elige qué ver con «Ver» en el embudo, las respuestas o el estado actual.')
            ->records(function (int $page, int $recordsPerPage): LengthAwarePaginator {
                $rows = $this->rows();

                return new LengthAwarePaginator(array_slice($rows, ($page - 1) * $recordsPerPage, $recordsPerPage, true), count($rows), $recordsPerPage, $page);
            })
            ->columns([
                TextColumn::make('phone')->label('Teléfono'),
                TextColumn::make('entered')->label('Llegada'),
                TextColumn::make('source')->label('Origen'),
                TextColumn::make('stage')->label('Etapa alcanzada'),
                TextColumn::make('state')->label('Estado actual'),
                TextColumn::make('payment')->label('Pago'),
                TextColumn::make('version')->label('Versión del embudo'),
            ])
            ->headerActions([
                Action::make('all')
                    ->label('Ver todos')
                    ->link()
                    ->visible(fn () => $this->group !== 'stage:prospectos')
                    ->action(fn () => $this->showGroup('stage:prospectos')),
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
            ->poll($this->getPollingInterval())
            ->paginated([10, 25, 50]);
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

        return $report->group($this->group)
            ->sortByDesc(fn (ConversionProspect $p) => $p->enteredAt->getTimestamp())
            ->mapWithKeys(fn (ConversionProspect $p) => [$p->phone => [
                'phone' => $p->phone,
                'entered' => $p->enteredAt->setTimezone(ConversionDashboard::timezone())->format('d/m/Y H:i'),
                'source' => match ($p->referralSourceType) {
                    'ad' => 'Anuncio '.$p->referralSourceId,
                    'post' => 'Publicación '.$p->referralSourceId,
                    default => $p->instrumented ? 'Sin dato de Meta' : 'Sin registro',
                },
                'stage' => ConversionReport::STAGES[ConversionReport::furthestStage($p)][0],
                'state' => ConversionReport::STATE_LABELS[$p->currentState($report->now, ConversionReport::inactiveHours())],
                'payment' => self::PAYMENT_LABELS[$p->paymentState] ?? ($p->planObserved ? 'Sin pago en curso' : '—'),
                'version' => $p->version !== null ? "v{$p->version}" : '—',
            ]])
            ->all();
    }
}
