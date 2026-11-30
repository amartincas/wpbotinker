<?php

namespace App\Filament\Widgets\Conversion;

use App\Platform\Commerce\ConversionReport;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

/** A row action that shows the prospects behind a number in the dashboard's prospect list. */
trait OpensProspectGroups
{
    /** @param  Closure(array<string, mixed>): string  $group  the ConversionReport::group() of the row */
    protected function groupAction(string $name, string $label, string $icon, Closure $group): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->link()
            ->action(function (array $record) use ($group) {
                $chosen = $group($record);
                $this->dispatch('conversion-group', group: $chosen)->to(ConversionProspectsTable::class);
                Notification::make()->info()->title('Lista de prospectos: '.ConversionReport::groupLabel($chosen))->body('Está más abajo, con el acceso a cada conversación.')->send();
            });
    }
}
