<?php

namespace App\Filament\Resources\CommercialExperiments;

use App\Filament\Pages\ConversionDashboard;
use App\Filament\Resources\CommercialExperiments\Pages\CreateCommercialExperiment;
use App\Filament\Resources\CommercialExperiments\Pages\EditCommercialExperiment;
use App\Filament\Resources\CommercialExperiments\Pages\ListCommercialExperiments;
use App\Filament\Resources\CommercialExperiments\Schemas\CommercialExperimentForm;
use App\Filament\Resources\CommercialExperiments\Tables\CommercialExperimentsTable;
use App\Models\CommercialExperiment;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class CommercialExperimentResource extends Resource
{
    protected static ?string $model = CommercialExperiment::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static ?string $navigationLabel = 'Experimentos comerciales';

    protected static ?string $modelLabel = 'experimento comercial';

    protected static ?string $pluralModelLabel = 'experimentos comerciales';

    public static function canAccess(): bool
    {
        return ConversionDashboard::canAccess();
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with('products');

        // Superusers see every store's experiments, an operator only their store's
        if (! Auth::user()?->is_super_admin) {
            $query->where('store_id', Auth::user()?->store_id);
        }

        return $query;
    }

    public static function form(Schema $schema): Schema
    {
        return CommercialExperimentForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CommercialExperimentsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCommercialExperiments::route('/'),
            'create' => CreateCommercialExperiment::route('/create'),
            'edit' => EditCommercialExperiment::route('/{record}/edit'),
        ];
    }
}
