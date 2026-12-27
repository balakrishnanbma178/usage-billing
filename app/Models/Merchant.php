<?php

namespace App\Models;

use App\Support\MerchantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Merchant extends Model
{
    protected $guarded = [];

    protected $attributes = ['currency' => 'INR', 'timezone' => 'Asia/Kolkata'];

    protected $hidden = ['api_key_hash'];

    protected $casts = ['usage_aggregated_at' => 'immutable_datetime'];

    public static function hashKey(string $apiKey): string
    {
        return hash('sha256', $apiKey);
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function plans(): HasMany
    {
        return $this->hasMany(Plan::class);
    }

    public function context(): MerchantContext
    {
        return new MerchantContext($this->id, $this->name, $this->currency, $this->timezone);
    }
}
