<?php

namespace App\Platform\Commerce;

/**
 * The conversion measurement as CSV text: its columns, its prospects and a
 * comparison. Phones are masked unless asked otherwise: only the first two
 * and the last four digits stay.
 */
class ConversionCsv
{
    public function summary(ConversionReport $report): string
    {
        $rows = [['columna', 'valor']];

        foreach ($report->summary() as $column => $value) {
            $rows[] = [$column, $value ?? 'NULL'];
        }

        return self::csv($rows);
    }

    public function prospects(ConversionReport $report, string $timezone, bool $mask = true): string
    {
        $rows = [['telefono', 'entrada', 'version', 'tipo_entrada', 'instrumentada', 'origen_tipo', 'origen_id', 'respondio', 'plan_7d', 'comprobante_7d', 'estado', 'madura', 'expuesto_oferta', 'presentacion', 'eligio_plan', 'envio_comprobante', 'pago_confirmado', 'estado_actual']];

        foreach ($report->prospects->sortBy(fn (ConversionProspect $p) => $p->enteredAt->getTimestamp()) as $p) {
            $rows[] = [
                $mask ? self::mask($p->phone) : $p->phone,
                $p->enteredAt->setTimezone($timezone)->format('Y-m-d H:i:s'),
                $p->version ?? '',
                $p->entryType,
                $p->instrumented ? 1 : 0,
                $p->referralSourceType ?? '',
                $p->referralSourceId ?? '',
                $p->replied ? 1 : 0,
                $p->plan7d ? 1 : 0,
                $p->receipt7d ? 1 : 0,
                $p->status(),
                $p->isMature($report->now) ? 1 : 0,
                // Observed up to the measurement, no window (the dashboard's monitoring numbers).
                $p->exposed() ? 1 : 0,
                $p->presentationAt === null ? 0 : ($p->presentationDeduced ? 'deducida' : 1),
                $p->planObserved ? 1 : 0,
                $p->receiptObserved ? 1 : 0,
                $p->paidObserved ? 1 : 0,
                $p->currentState($report->now, ConversionReport::inactiveHours()),
            ];
        }

        return self::csv($rows);
    }

    /** @param  array{rows: list<array<string, mixed>>, a: array<string, mixed>, b: array<string, mixed>}  $comparison */
    public function comparison(array $comparison, string $labelA, string $labelB): string
    {
        $rows = [['indicador', $labelA, $labelB, 'diferencia']];

        foreach ($comparison['rows'] as $row) {
            $rows[] = [$row['label'], $row['a'] ?? 'NULL', $row['b'] ?? 'NULL', $row['difference'] ?? 'NULL'];
        }

        $rows[] = ['cohorte', $comparison['a']['complete'] ? 'completa' : 'incompleta', $comparison['b']['complete'] ? 'completa' : 'incompleta', ''];

        return self::csv($rows);
    }

    public static function mask(string $phone): string
    {
        return strlen($phone) > 6 ? substr($phone, 0, 2).str_repeat('*', strlen($phone) - 6).substr($phone, -4) : str_repeat('*', strlen($phone));
    }

    /** @param  list<list<int|float|string>>  $rows */
    private static function csv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');

        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
