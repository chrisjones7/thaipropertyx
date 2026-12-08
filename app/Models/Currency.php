<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Currency extends Model
{
    protected $fillable = [
        'iso_code',
        'iso_numeric',
        'name',
        'symbol',
        'decimal_places',
        'is_active',
        'billing_enabled',
        'property_enabled',
        'stripe_supported',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'decimal_places' => 'integer',
            'is_active' => 'boolean',
            'billing_enabled' => 'boolean',
            'property_enabled' => 'boolean',
            'stripe_supported' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function subscriptionPlanPrices(): HasMany
    {
        return $this->hasMany(SubscriptionPlanPrice::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeBillingEnabled(Builder $query): Builder
    {
        return $query
            ->active()
            ->where('billing_enabled', true);
    }

    public function scopePropertyEnabled(Builder $query): Builder
    {
        return $query
            ->active()
            ->where('property_enabled', true);
    }

    public function scopeStripeEnabled(Builder $query): Builder
    {
        return $query
            ->billingEnabled()
            ->where('stripe_supported', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query
            ->orderBy('sort_order')
            ->orderBy('name');
    }

    public function isZeroDecimal(): bool
    {
        return $this->decimal_places === 0;
    }
}

