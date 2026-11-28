<?php

namespace App\Filament\Resources\CommercialExperiments\Schemas;

use App\Filament\Pages\ConversionDashboard;
use App\Models\CommercialExperiment;
use App\Models\Store;
use App\Platform\Commerce\ConversionMetrics;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;

class CommercialExperimentForm
{
    private const STATUS_LABELS = [
        CommercialExperiment::STATUS_DRAFT => 'Borrador',
        CommercialExperiment::STATUS_RUNNING => 'En curso',
        CommercialExperiment::STATUS_CLOSED => 'Cerrado',
    ];

    private const DECISION_LABELS = [
        'mantener' => 'Mantener el cambio',
        'revertir' => 'Revertir el cambio',
        'ampliar' => 'Ampliar a 28 días',
        'no_concluyente' => 'No concluyente',
    ];

    public static function configure(Schema $schema): Schema
    {
        $tz = ConversionDashboard::timezone();
        // Once it ran, what it is compared with and from when stay as they were.
        $locked = fn (?CommercialExperiment $record) => $record !== null && $record->status !== CommercialExperiment::STATUS_DRAFT;
        $store = fn (Get $get, ?CommercialExperiment $record) => Auth::user()?->is_super_admin ? ((int) ($record?->store_id ?? $get('store_id')) ?: null) : Auth::user()?->store_id;

        return $schema->components([
            Select::make('store_id')->label('Tienda')
                ->options(fn () => Store::orderBy('name')->pluck('name', 'id')->all())
                ->visible(fn () => (bool) Auth::user()?->is_super_admin)
                ->required(fn () => (bool) Auth::user()?->is_super_admin)
                ->disabled(fn (?CommercialExperiment $record) => $record !== null)
                ->live(),
            TextInput::make('name')->label('Nombre')->required()->maxLength(255),
            Textarea::make('hypothesis')->label('Hipótesis')->rows(2),
            Textarea::make('change_summary')->label('Cambio aplicado')->helperText('Qué se cambió exactamente y dónde (por ejemplo, las instrucciones de pago de la tienda).')->rows(3),
            Select::make('product_ids')->label('Productos medidos')
                ->helperText('Productos de la tienda con embudo guiado. Se comparan uno por uno, nunca sumados.')
                ->multiple()
                ->options(fn (Get $get, ?CommercialExperiment $record) => ($id = $store($get, $record)) ? app(ConversionMetrics::class)->products($id) : [])
                ->required()
                ->disabled($locked)
                ->dehydrated(false),
            DateTimePicker::make('baseline_from')->label('Línea base: entradas desde')->timezone($tz)->seconds(false)->required()->disabled($locked),
            DateTimePicker::make('baseline_to')->label('Línea base: entradas hasta (excluido)')->timezone($tz)->seconds(false)->required()->disabled($locked),
            DateTimePicker::make('started_at')->label('Inicio del experimento (T0)')
                ->helperText('Fecha y hora exactas en que se publicó el cambio. Al menos 9 días después del fin de la línea base.')
                ->timezone($tz)->seconds(false)->required()->disabled($locked),
            Select::make('capture_days')->label('Captación')->options([14 => '14 días', 28 => '28 días'])->default(14)->required()->selectablePlaceholder(false),
            Select::make('status')->label('Estado')
                ->options(fn (?CommercialExperiment $record) => self::statusOptions($record))
                ->default(CommercialExperiment::STATUS_DRAFT)->required()->selectablePlaceholder(false),
            Select::make('decision')->label('Decisión')->options(self::DECISION_LABELS)->placeholder('Sin decisión'),
            Textarea::make('decision_note')->label('Motivo de la decisión')->rows(2),
        ]);
    }

    /** Only the statuses it can go to from where it is. */
    private static function statusOptions(?CommercialExperiment $record): array
    {
        $allowed = match ($record?->status) {
            CommercialExperiment::STATUS_RUNNING => [CommercialExperiment::STATUS_RUNNING, CommercialExperiment::STATUS_CLOSED],
            CommercialExperiment::STATUS_CLOSED => [CommercialExperiment::STATUS_CLOSED],
            default => [CommercialExperiment::STATUS_DRAFT, CommercialExperiment::STATUS_RUNNING],
        };

        return array_intersect_key(self::STATUS_LABELS, array_flip($allowed));
    }
}
