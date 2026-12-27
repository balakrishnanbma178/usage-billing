<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;

class InvoiceLine extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'period_start' => DateOnly::class,
        'period_end' => DateOnly::class,
    ];
}
