<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\BillingCycle;
use App\Support\CyclePeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Subscription extends Model
{
    protected $guarded = [];

    protected $casts = [
        'billing_cycle' => BillingCycle::class,
        'started_on' => DateOnly::class,
        'ended_on' => DateOnly::class,
        'unbilled_from' => DateOnly::class,
        'bill_at' => 'immutable_datetime',
    ];

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function segments(): HasMany
    {
        return $this->hasMany(SubscriptionSegment::class)->orderBy('starts_on');
    }

    /** Exclusive end of the period the next invoice will cover, or null when fully billed. */
    public function nextPeriodEnd(): ?CarbonImmutable
    {
        if ($this->ended_on && $this->unbilled_from->gte($this->ended_on)) {
            return null;
        }

        $cycleEnd = CyclePeriod::containing($this->billing_cycle, $this->unbilled_from)->end;

        return $this->ended_on ? $cycleEnd->min($this->ended_on) : $cycleEnd;
    }

    /** Set bill_at to one hour after the last billed day stops accepting late events. */
    public function scheduleNextBill(string $timezone): void
    {
        $end = $this->nextPeriodEnd();

        $this->bill_at = $end === null ? null : CarbonImmutable::parse($end->toDateString(), $timezone)
            ->addHours(config('billing.late_window_hours') + 1)
            ->utc();
    }
}
