<?php

namespace App\Filament\Resources\CommercialExperiments\Pages;

use App\Filament\Resources\CommercialExperiments\CommercialExperimentResource;
use App\Models\CommercialExperiment;
use App\Platform\Commerce\ConversionExperiments;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditCommercialExperiment extends EditRecord
{
    protected static string $resource = CommercialExperimentResource::class;

    /** The experiment was a draft when this save started. */
    protected bool $wasDraft = false;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['product_ids'] = $this->record->products()->pluck('products.id')->all();

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var CommercialExperiment $record */
        $record = $this->record;
        // The store never changes; the fixed fields are disabled once it ran, so they come from the record.
        unset($data['store_id']);
        $draft = $this->wasDraft = $record->status === CommercialExperiment::STATUS_DRAFT;

        $problem = app(ConversionExperiments::class)->problem(
            $record->store_id,
            $draft ? CreateCommercialExperiment::productIds($this->data['product_ids'] ?? []) : $record->products()->pluck('products.id')->all(),
            $draft ? CreateCommercialExperiment::time($data['baseline_from'] ?? null) : $record->baseline_from,
            $draft ? CreateCommercialExperiment::time($data['baseline_to'] ?? null) : $record->baseline_to,
            $draft ? CreateCommercialExperiment::time($data['started_at'] ?? null) : $record->started_at,
            (string) ($data['status'] ?? $record->status),
            $record->id,
        );

        if ($problem !== null) {
            Notification::make()->danger()->title($problem)->send();
            $this->halt();
        }

        return $data;
    }

    protected function afterSave(): void
    {
        // Only a draft's products can change: once it ran they are fixed, like its baseline.
        if ($this->wasDraft) {
            $this->record->products()->sync(CreateCommercialExperiment::productIds($this->data['product_ids'] ?? []));
        }
    }
}
