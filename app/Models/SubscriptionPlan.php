<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionPlan extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'description',
        'max_uploaded_properties',
        'max_received_properties',
        'max_storage_bytes',
        'max_images_per_property',
        'max_connected_websites',
        'max_agency_users',
        'trial_days',
        'reso_access',
        'stripe_product_id',
        'stripe_mode',
        'is_active',
        'is_public',
        'is_default',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'max_uploaded_properties' => 'integer',
            'max_received_properties' => 'integer',
            'max_storage_bytes' => 'integer',
            'max_images_per_property' => 'integer',
            'max_connected_websites' => 'integer',
            'max_agency_users' => 'integer',
            'trial_days' => 'integer',
            'reso_access' => 'boolean',
            'is_active' => 'boolean',
            'is_public' => 'boolean',
            'is_default' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function prices(): HasMany
    {
        return $this->hasMany(SubscriptionPlanPrice::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(AgencySubscription::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopePubliclyAvailable(Builder $query): Builder
    {
        return $query
            ->where('is_active', true)
            ->where('is_public', true);
    }

    public function scopeDefaultPlan(Builder $query): Builder
    {
        return $query
            ->where('is_active', true)
            ->where('is_public', true)
            ->where('is_default', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query
            ->orderBy('sort_order')
            ->orderBy('name');
    }

    public function scopeStripeMode(
        Builder $query,
        string $mode
    ): Builder {
        if (!in_array($mode, ['test', 'live'], true)) {
            throw new \InvalidArgumentException(
                'Invalid Stripe mode.'
            );
        }

        return $query->where('stripe_mode', $mode);
    }

    public function hasStripeProduct(): bool
    {
        return is_string($this->stripe_product_id)
            && str_starts_with(
                $this->stripe_product_id,
                'prod_'
            )
            && strlen($this->stripe_product_id) > 5;
    }

    public function hasStripeIdentifiers(): bool
    {
        return $this->stripe_product_id !== null;
    }

    public function isStripeTestMode(): bool
    {
        return $this->stripe_mode === 'test';
    }

    public function isStripeLiveMode(): bool
    {
        return $this->stripe_mode === 'live';
    }

    public function matchesStripeMode(
        string $mode
    ): bool {
        return in_array($mode, ['test', 'live'], true)
            && $this->stripe_mode === $mode;
    }

    public function canAssignStripeMode(
        string $mode
    ): bool {
        if (!in_array($mode, ['test', 'live'], true)) {
            return false;
        }

        if ($this->stripe_mode === null) {
            return !$this->hasStripeIdentifiers();
        }

        return $this->matchesStripeMode($mode);
    }
}
