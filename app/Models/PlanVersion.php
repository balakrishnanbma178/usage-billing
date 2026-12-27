<?php

namespace App\Models;

use App\Support\PlanTerms;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlanVersion extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = [
        'version' => 'integer',
        'base_price_minor' => 'integer',
        'included_units' => 'integer',
        'overage_rate_micros' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Plan versions are immutable; add a new version instead.'));
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function terms(): PlanTerms
    {
        return new PlanTerms(
            $this->id,
            $this->plan_id,
            $this->plan->name,
            $this->plan->billing_cycle->value,
            $this->base_price_minor,
            $this->included_units,
            $this->overage_rate_micros,
        );
    }
}
