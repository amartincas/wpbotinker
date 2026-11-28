<?php

namespace App\Filament\Widgets\Conversion;

use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ConversionStats extends StatsOverviewWidget
{
    use ReadsConversionReport;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    protected function getStats(): array
    {
        $report = $this->conversionReport();

        if ($report === null) {
            return [Stat::make($this->notMeasuredMessage(), '—')->description('La conversión se mide por producto y período, nunca sumando varios.')];
        }

        $s = $report->summary();
        $complete = $report->isComplete();
        $state = $complete ? 'Cohorte madura' : 'Observado: final desde el '.$this->finalFrom($report);

        return [
            Stat::make('Prospectos únicos', $s['prospectos'])
                ->description("Nuevos {$s['prospectos_nuevos']} · contacto previo {$s['prospectos_contacto_previo']} · ambiguos {$s['entradas_ambiguas']} · sin mensaje {$s['anomalias_sin_mensaje']}"),
            Stat::make('Eligieron plan (7 días)', $s['eligieron_plan_7d'])->description($state),
            Stat::make('Enviaron comprobante (7 días)', $s['enviaron_comprobante_7d'])
                ->description("En revisión {$s['principal_en_revision']} · no reflejados {$s['principal_no_reflejado']} · rechazados {$s['principal_rechazado']}"),
            Stat::make('Pagos confirmados (7 días)', $s['pagos_confirmados_7d'])
                ->description("Comprobante 7-9 días {$s['principal_confirmado_comprobante_7_9d']} · después del día 9 {$s['principal_confirmado_posterior_9d']}"),
            Stat::make('Conversión a pago confirmado', $complete ? self::percent($s['conversion_general_pct']) : '—')
                ->description($complete ? 'Pagos confirmados / prospectos únicos' : $state)
                ->color($complete ? 'success' : 'warning'),
            Stat::make('Conversión de prospectos nuevos', $complete ? self::percent($s['conversion_nuevos_pct']) : '—')
                ->description($complete ? 'Contacto previo: '.self::percent($s['conversion_contacto_previo_pct']) : $state)
                ->color($complete ? 'success' : 'warning'),
        ];
    }
}
