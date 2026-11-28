<?php

namespace App\Filament\Resources\CommercialExperiments\Pages;

use App\Filament\Resources\CommercialExperiments\CommercialExperimentResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCommercialExperiments extends ListRecords
{
    protected static string $resource = CommercialExperimentResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
