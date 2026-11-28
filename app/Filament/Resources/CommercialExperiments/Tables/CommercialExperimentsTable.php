<?php

namespace App\Filament\Resources\CommercialExperiments\Tables;

use App\Filament\Pages\ConversionComparisonPage;
use App\Filament\Pages\ConversionDashboard;
use App\Models\CommercialExperiment;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class CommercialExperimentsTable
{
    public static function configure(Table $table): Table
    {
        $tz = ConversionDashboard::timezone();

        return $table
            ->columns([
                TextColumn::make('store.name')->label('Tienda')->visible(fn () => (bool) Auth::user()?->is_super_admin),
                TextColumn::make('name')->label('Nombre')->searchable(),
                TextColumn::make('status')->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state) => ['draft' => 'Borrador', 'running' => 'En curso', 'closed' => 'Cerrado'][$state] ?? $state),
                TextColumn::make('products.name')->label('Productos')->badge(),
                TextColumn::make('started_at')->label('T0')->dateTime('d/m/Y H:i', $tz)->sortable(),
                TextColumn::make('capture_days')->label('Captación')->suffix(' días'),
                TextColumn::make('decision')->label('Decisión')->placeholder('—'),
            ])
            ->defaultSort('started_at', 'desc')
            ->recordActions([
                Action::make('compare')
                    ->label('Comparar')
                    ->icon('heroicon-o-scale')
                    ->url(fn (CommercialExperiment $record) => ConversionComparisonPage::getUrl(['filters' => [
                        'store_id' => $record->store_id,
                        'product_id' => $record->products->first()?->id,
                        'mode' => ConversionComparisonPage::MODE_EXPERIMENT,
                        'experiment_id' => $record->id,
                    ]])),
                EditAction::make(),
            ]);
    }
}
