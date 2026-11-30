<?php

namespace App\Filament\Widgets\Conversion;

use App\Filament\Pages\ConversionDashboard;
use App\Platform\Commerce\ConversionMetrics;
use App\Platform\Commerce\ConversionProspect;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** The main indicators of the period, as observed up to now, and both conversion rates. */
class ConversionStats extends StatsOverviewWidget
{
    use ReadsConversionReport;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $heading = 'Indicadores principales';

    protected function getDescription(): ?string
    {
        $report = $this->conversionReport();

        return $report === null
            ? null
            : 'Actualizado a las '.$report->now->setTimezone(ConversionDashboard::timezone())->format('H:i:s').' · se actualiza cada '.ConversionMetrics::refreshSeconds().' s.';
    }

    protected function getStats(): array
    {
        $report = $this->conversionReport();

        if ($report === null) {
            return [Stat::make($this->notMeasuredMessage(), '—')->description('La conversión se mide por producto, nunca sumando varios.')];
        }

        $s = $report->summary();
        $c = $report->conversion();
        $prospects = $report->prospects;
        $count = fn (callable $test) => $prospects->filter($test)->count();
        $presented = $count(fn (ConversionProspect $p) => $p->presentationAt !== null);
        $deduced = $count(fn (ConversionProspect $p) => $p->presentationDeduced);

        return [
            Stat::make('Clics en anuncios', 'No disponible')
                ->description('Hace falta conectar la API de anuncios de Meta: hoy solo se conocen los clics que terminaron en conversación.')
                ->color('gray'),
            Stat::make('Conversaciones iniciadas', $report->conversationsStarted ?? 0)
                ->description('De toda la tienda: una conversación no tiene producto cuando empieza.'),
            Stat::make('Prospectos únicos', $prospects->count())
                ->description("Personas que entraron al embudo del producto · nuevas {$s['prospectos_nuevos']} · con contacto previo {$s['prospectos_contacto_previo']}"),
            Stat::make('Recibieron la presentación', $presented)
                ->description($deduced > 0 ? "{$deduced} deducidas (entradas anteriores al registro)" : 'La presentación del producto salió a la conversación'),
            Stat::make('Expuestos a la oferta', $c['exposed'])
                ->description('Recibieron la presentación, vieron la lista de planes o eligieron un plan'),
            Stat::make('Eligieron un plan', $count(fn (ConversionProspect $p) => $p->planObserved)),
            Stat::make('Enviaron comprobante', $count(fn (ConversionProspect $p) => $p->receiptObserved)),
            Stat::make('Pagos confirmados', $count(fn (ConversionProspect $p) => $p->paidObserved)),
            Stat::make('Conversión comercial', self::percent($c['rate']))
                ->description('Pagos confirmados / expuestos a la oferta · en proceso '.$c['in_process'].' · sin actividad reciente '.$c['without_activity']
                    .($c['small_sample'] ? ' · muestra pequeña: no sacar conclusiones' : ''))
                ->color($c['small_sample'] ? 'warning' : 'success'),
            Stat::make('Conversión de la cohorte (método validado)', self::percent($c['validated_rate']))
                ->description('Pagos confirmados en 7 días / prospectos · '.($c['validated_complete'] ? 'cohorte completa' : 'cohorte abierta: definitiva desde el '.$this->finalFrom($report)))
                ->color($c['validated_complete'] ? 'success' : 'gray'),
        ];
    }
}
