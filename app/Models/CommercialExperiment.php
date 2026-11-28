<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use InvalidArgumentException;

/**
 * A commercial change and when it was published (T0), with the baseline
 * cohort it is compared with. Draft → running → closed; once running, T0
 * and the baseline never change. Its numbers are always measured, never
 * stored (App\Platform\Commerce\ConversionExperiments).
 */
#[Fillable([
    'store_id', 'name', 'hypothesis', 'change_summary', 'baseline_from', 'baseline_to',
    'started_at', 'capture_days', 'status', 'decision', 'decision_note', 'created_by',
])]
class CommercialExperiment extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_RUNNING = 'running';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_RUNNING, self::STATUS_CLOSED];

    public const CAPTURE_DAYS = [14, 28];

    public const DECISIONS = ['mantener', 'revertir', 'ampliar', 'no_concluyente'];

    private const TRANSITIONS = [
        self::STATUS_DRAFT => [self::STATUS_RUNNING],
        self::STATUS_RUNNING => [self::STATUS_CLOSED],
        self::STATUS_CLOSED => [],
    ];

    /** Fixed once the experiment runs: what it is compared with and from when. */
    private const FIXED_WHILE_RUNNING = ['store_id', 'baseline_from', 'baseline_to', 'started_at'];

    protected $attributes = [
        'status' => self::STATUS_DRAFT,
        'capture_days' => 14,
    ];

    protected function casts(): array
    {
        return [
            'baseline_from' => 'immutable_datetime',
            'baseline_to' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'capture_days' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $experiment) {
            if (! in_array($experiment->status, self::STATUSES, true)) {
                throw new InvalidArgumentException("Unknown experiment status [{$experiment->status}].");
            }

            if (! in_array((int) $experiment->capture_days, self::CAPTURE_DAYS, true)) {
                throw new InvalidArgumentException('An experiment captures 14 or 28 days.');
            }

            if ($experiment->decision !== null && ! in_array($experiment->decision, self::DECISIONS, true)) {
                throw new InvalidArgumentException("Unknown experiment decision [{$experiment->decision}].");
            }
        });

        static::updating(function (self $experiment) {
            $from = $experiment->getOriginal('status');

            if ($experiment->isDirty('status') && ! in_array($experiment->status, self::TRANSITIONS[$from] ?? [], true)) {
                throw new InvalidArgumentException("An experiment cannot go from [{$from}] to [{$experiment->status}].");
            }

            if ($from !== self::STATUS_DRAFT && $experiment->isDirty(self::FIXED_WHILE_RUNNING)) {
                throw new InvalidArgumentException('The baseline and the start of an experiment that ran never change.');
            }
        });
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'commercial_experiment_product');
    }

    /** The end of its capture, excluded: T0 plus its capture days. */
    public function captureEndsAt(): CarbonImmutable
    {
        return $this->started_at->addDays((int) $this->capture_days);
    }
}
