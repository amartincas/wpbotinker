<?php

namespace App\Filament\Widgets\Conversion;

use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Where the prospects came from: the store's conversations and Meta's referral, as far as it is known. */
class ConversionAcquisition extends StatsOverviewWidget
{
    use ReadsConversionReport;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $heading = 'Adquisición';

    protected ?string $description = 'Del anuncio a la llegada del prospecto. El origen se conoce para las entradas registradas desde el 29/11/2026.';

    protected function getStats(): array
    {
        $report = $this->conversionReport();

        if ($report === null) {
            return [Stat::make($this->notMeasuredMessage(), '—')];
        }

        $a = $report->acquisition();
        $ads = collect($a['top_ads'])->map(fn (int $count, string $id) => "{$id} ({$count})")->implode(' · ');

        return [
            Stat::make('Clics en anuncios', 'No disponible')->color('gray'),
            Stat::make('Conversaciones iniciadas en la tienda', $a['conversations']),
            Stat::make('Prospectos del producto', $a['prospects'])
                ->description($a['conversations'] > 0 ? 'Los prospectos incluyen personas que ya habían escrito antes del período' : null),
            Stat::make('Llegaron desde un anuncio', $a['from_ads'])
                ->description($ads !== '' ? 'Anuncios (id de Meta): '.$ads : 'Según el dato de referencia que envía Meta (source_type = ad)'),
            Stat::make('Llegaron desde una publicación', $a['from_posts'])
                ->description('source_type = post: una publicación, no un anuncio'),
            Stat::make('Sin dato de origen', $a['without_referral'] + $a['not_instrumented'])
                ->description("Sin referencia de Meta {$a['without_referral']} · entradas anteriores al registro {$a['not_instrumented']}"),
        ];
    }
}
