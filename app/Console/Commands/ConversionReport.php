<?php

namespace App\Console\Commands;

use App\Platform\Commerce\ConversionFilter;
use App\Platform\Commerce\ConversionMetrics;
use Illuminate\Console\Command;

/**
 * Read only: the conversion dashboard's numbers for one product, with the
 * validated query's column names, to compare both side by side.
 */
class ConversionReport extends Command
{
    protected $signature = 'botinker:conversion
        {--store= : Store id}
        {--product= : Product id}
        {--from= : First local day of entry (YYYY-MM-DD)}
        {--until= : Last local day of entry, included (YYYY-MM-DD)}';

    protected $description = 'Read-only conversion of a guided funnel product, as the conversion dashboard computes it';

    public function handle(ConversionMetrics $metrics): int
    {
        foreach (['store', 'product', 'from', 'until'] as $option) {
            if (blank($this->option($option))) {
                $this->error("Missing --{$option}.");

                return self::INVALID;
            }
        }

        $filter = ConversionFilter::forLocalDays(
            storeId: (int) $this->option('store'),
            productId: (int) $this->option('product'),
            firstDay: (string) $this->option('from'),
            lastDay: (string) $this->option('until'),
            timezone: (string) config('botinker.display_timezone', 'America/Bogota'),
            internalPhones: (array) config('botinker.conversion_metrics.internal_phones', []),
        );

        $this->line("Entries from {$filter->from->toDateTimeString()} to {$filter->to->toDateTimeString()} UTC (end excluded).");
        $this->table(['column', 'value'], collect($metrics->report($filter)->summary())
            ->map(fn ($value, $column) => [$column, $value ?? 'NULL'])->values()->all());

        return self::SUCCESS;
    }
}
