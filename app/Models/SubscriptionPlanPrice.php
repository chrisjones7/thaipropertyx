<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionPlanPrice extends Model
{
    protected $fillable = [
        'subscription_plan_id',
        'currency_id',
        'billing_interval',
        'amount',
        'stripe_price_id',
        'stripe_mode',
        'is_active',
        'is_public',
        'effective_from',
        'effective_until',
        'supersedes_price_id',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:4',
            'is_active' => 'boolean',
            'is_public' => 'boolean',
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(
            SubscriptionPlan::class,
            'subscription_plan_id'
        );
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(AgencySubscription::class);
    }

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(
            self::class,
            'supersedes_price_id'
        );
    }

    public function successorPrices(): HasMany
    {
        return $this->hasMany(
            self::class,
            'supersedes_price_id'
        );
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeEffective(Builder $query): Builder
    {
        $now = now();

        return $query
            ->where(function (Builder $query) use ($now) {
                $query->whereNull('effective_from')
                    ->orWhere('effective_from', '<=', $now);
            })
            ->where(function (Builder $query) use ($now) {
                $query->whereNull('effective_until')
                    ->orWhere('effective_until', '>', $now);
            });
    }

    public function scopePubliclyAvailable(Builder $query): Builder
    {
        return $query
            ->active()
            ->effective()
            ->where('is_public', true)
            ->whereHas('plan', function (Builder $query) {
                $query->publiclyAvailable();
            })
            ->whereHas('currency', function (Builder $query) {
                $query->where('is_active', true)
                    ->where('billing_enabled', true);
            });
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

    public function hasStripePrice(): bool
    {
        return is_string($this->stripe_price_id)
            && str_starts_with(
                $this->stripe_price_id,
                'price_'
            )
            && strlen($this->stripe_price_id) > 6;
    }

    public function hasStripeIdentifiers(): bool
    {
        return $this->stripe_price_id !== null;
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

    public function hasMatchingStripeProduct(): bool
    {
        if (
            !$this->hasStripePrice()
            || !in_array(
                $this->stripe_mode,
                ['test', 'live'],
                true
            )
        ) {
            return false;
        }

        $plan = $this->plan;

        return $plan !== null
            && $plan->hasStripeProduct()
            && $plan->matchesStripeMode(
                $this->stripe_mode
            );
    }

    public function isFree(): bool
    {
        return preg_match(
            '/^0+(?:\.0+)?$/',
            (string) $this->amount
        ) === 1;
    }

    public function isMonthly(): bool
    {
        return $this->billing_interval === 'monthly';
    }

    public function isAnnual(): bool
    {
        return $this->billing_interval === 'annual';
    }
}
