<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AgencySubscription extends Model
{
    protected $fillable = [
        'agency_id',
        'subscription_plan_id',
        'subscription_plan_price_id',
        'onboarding_method',
        'subscription_type',
        'status',
        'billing_method',
        'billing_interval',
        'currency',
        'subscription_price',
        'starts_at',
        'trial_ends_at',
        'expires_at',
        'current_period_starts_at',
        'current_period_ends_at',
        'next_billing_at',
        'auto_renew',
        'cancel_at_period_end',
        'cancelled_at',
        'stripe_customer_id',
        'stripe_subscription_id',
        'stripe_price_id',
        'stripe_mode',
        'admin_notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'subscription_price' => 'decimal:4',
            'starts_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'expires_at' => 'datetime',
            'current_period_starts_at' => 'datetime',
            'current_period_ends_at' => 'datetime',
            'next_billing_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'auto_renew' => 'boolean',
            'cancel_at_period_end' => 'boolean',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(
            SubscriptionPlan::class,
            'subscription_plan_id'
        );
    }

    public function planPrice(): BelongsTo
    {
        return $this->belongsTo(
            SubscriptionPlanPrice::class,
            'subscription_plan_price_id'
        );
    }

    public function billingCurrency(): BelongsTo
    {
        return $this->belongsTo(
            Currency::class,
            'currency',
            'iso_code'
        );
    }

    public function events(): HasMany
    {
        return $this->hasMany(SubscriptionEvent::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeManual(Builder $query): Builder
    {
        return $query->where('onboarding_method', 'manual');
    }

    public function scopeSelfService(Builder $query): Builder
    {
        return $query->where('onboarding_method', 'self_service');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    public function scopeTrialling(Builder $query): Builder
    {
        return $query->where('status', 'trialling');
    }

    public function scopePaid(Builder $query): Builder
    {
        return $query->where('subscription_type', 'paid');
    }

    public function scopeComplimentary(Builder $query): Builder
    {
        return $query->where(
            'subscription_type',
            'complimentary'
        );
    }

    public function scopeStripeBilled(Builder $query): Builder
    {
        return $query->where('billing_method', 'stripe');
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

    public function isManual(): bool
    {
        return $this->onboarding_method === 'manual';
    }

    public function isSelfService(): bool
    {
        return $this->onboarding_method === 'self_service';
    }

    public function isTrial(): bool
    {
        return $this->subscription_type === 'trial';
    }

    public function isFree(): bool
    {
        return $this->subscription_type === 'free';
    }

    public function isPaid(): bool
    {
        return $this->subscription_type === 'paid';
    }

    public function isComplimentary(): bool
    {
        return $this->subscription_type === 'complimentary';
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isTrialling(): bool
    {
        return $this->status === 'trialling';
    }

    public function isExpired(): bool
    {
        return $this->status === 'expired'
            || (
                $this->expires_at !== null
                && $this->expires_at->lessThanOrEqualTo(now())
            );
    }

    public function hasTrialExpired(): bool
    {
        return $this->trial_ends_at !== null
            && $this->trial_ends_at->lessThanOrEqualTo(now());
    }

    public function hasNoExpiry(): bool
    {
        return $this->expires_at === null
            && (
                !$this->isTrialling()
                || $this->trial_ends_at === null
            );
    }

    public function usesStripe(): bool
    {
        return $this->billing_method === 'stripe';
    }

    public function usesManualBilling(): bool
    {
        return $this->billing_method === 'manual';
    }

    public function hasRecurringBilling(): bool
    {
        return $this->billing_method !== 'none'
            && in_array(
                $this->billing_interval,
                ['monthly', 'annual'],
                true
            );
    }

    public function hasStripeCustomer(): bool
    {
        return is_string($this->stripe_customer_id)
            && str_starts_with(
                $this->stripe_customer_id,
                'cus_'
            )
            && strlen($this->stripe_customer_id) > 4;
    }

    public function hasStripeSubscription(): bool
    {
        return is_string($this->stripe_subscription_id)
            && str_starts_with(
                $this->stripe_subscription_id,
                'sub_'
            )
            && strlen($this->stripe_subscription_id) > 4;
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
        return $this->stripe_customer_id !== null
            || $this->stripe_subscription_id !== null
            || $this->stripe_price_id !== null;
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
