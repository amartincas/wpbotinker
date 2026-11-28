<?php

namespace App\Filament\Resources\CommercialExperiments\Pages;

use App\Filament\Resources\CommercialExperiments\CommercialExperimentResource;
use App\Platform\Commerce\ConversionExperiments;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreateCommercialExperiment extends CreateRecord
{
    protected static string $resource = CommercialExperimentResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = Auth::user();
        // An operator's experiment is always of their own store.
        $data['store_id'] = $user?->is_super_admin ? (int) ($data['store_id'] ?? 0) : $user?->store_id;
        $data['created_by'] = $user?->id;

        $problem = app(ConversionExperiments::class)->problem(
            (int) $data['store_id'],
            self::productIds($this->data['product_ids'] ?? []),
            self::time($data['baseline_from'] ?? null),
            self::time($data['baseline_to'] ?? null),
            self::time($data['started_at'] ?? null),
            (string) ($data['status'] ?? 'draft'),
        );

        if ($problem !== null) {
            Notification::make()->danger()->title($problem)->send();
            $this->halt();
        }

        return $data;
    }

    protected function afterCreate(): void
    {
        $this->record->products()->sync(self::productIds($this->data['product_ids'] ?? []));
    }

    /** @return list<int> */
    public static function productIds(mixed $ids): array
    {
        return array_values(array_unique(array_map('intval', (array) $ids)));
    }

    public static function time(mixed $value): ?CarbonImmutable
    {
        return filled($value) ? CarbonImmutable::parse($value, config('app.timezone'))->utc() : null;
    }
}
