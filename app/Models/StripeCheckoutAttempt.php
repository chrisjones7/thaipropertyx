<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StripeCheckoutAttempt extends Model
{
    protected $fillable = [
        'agency_id',
        'agency_subscription_id',
        'subscription_plan_price_id',
        'user_id',
        'attempt_uuid',
        'stripe_mode',
        'stripe_checkout_session_id',
        'stripe_customer_id',
        'stripe_subscription_id',
        'stripe_price_id',
        'amount',
        'currency',
        'billing_interval',
        'status',
        'active_subscription_key',
        'payment_status',
        'idempotency_key',
        'creation_attempts',
        'creation_started_at',
        'session_created_at',
        'expires_at',
        'completed_at',
        'cancelled_at',
        'failed_at',
        'payment_confirmed_at',
        'subscription_activated_at',
        'last_reconciled_at',
        'last_attempted_at',
        'failure_code',
        'failure_reason',
    ];

    protected $hidden = [
        'idempotency_key',
        'failure_reason',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:4',
            'active_subscription_key' => 'integer',
            'creation_attempts' => 'integer',
            'creation_started_at' => 'datetime',
            'session_created_at' => 'datetime',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'failed_at' => 'datetime',
            'payment_confirmed_at' => 'datetime',
            'subscription_activated_at' => 'datetime',
            'last_reconciled_at' => 'datetime',
            'last_attempted_at' => 'datetime',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(
            AgencySubscription::class,
            'agency_subscription_id'
        );
    }

    public function planPrice(): BelongsTo
    {
        return $this->belongsTo(
            SubscriptionPlanPrice::class,
            'subscription_plan_price_id'
        );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function billingCurrency(): BelongsTo
    {
        return $this->belongsTo(
            Currency::class,
            'currency',
            'iso_code'
        );
    }

    public function scopeForAgency(
        Builder $query,
        int $agencyId
    ): Builder {
        return $query->where('agency_id', $agencyId);
    }

    public function scopeForSubscription(
        Builder $query,
        int $subscriptionId
    ): Builder {
        return $query->where(
            'agency_subscription_id',
            $subscriptionId
        );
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

    public function scopePending(
        Builder $query
    ): Builder {
        return $query->where('status', 'pending');
    }

    public function scopeCreating(
        Builder $query
    ): Builder {
        return $query->where('status', 'creating');
    }

    public function scopeOpen(
        Builder $query
    ): Builder {
        return $query->where('status', 'open');
    }

    public function scopeCompleted(
        Builder $query
    ): Builder {
        return $query->where('status', 'completed');
    }

    public function scopeOutstanding(
        Builder $query
    ): Builder {
        return $query->whereNotNull(
            'active_subscription_key'
        );
    }

    public function scopeReconciliationRequired(
        Builder $query
    ): Builder {
        return $query->where(
            'status',
            'reconciliation_required'
        );
    }

    public function scopePastExpiry(
        Builder $query
    ): Builder {
        return $query
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now());
    }

    public function scopePaymentConfirmed(
        Builder $query
    ): Builder {
        return $query
            ->where('payment_status', 'paid')
            ->whereNotNull('payment_confirmed_at');
    }

    public function scopeActivated(
        Builder $query
    ): Builder {
        return $query->whereNotNull(
            'subscription_activated_at'
        );
    }

    public function scopeNewestFirst(
        Builder $query
    ): Builder {
        return $query
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isCreating(): bool
    {
        return $this->status === 'creating';
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    public function isExpired(): bool
    {
        return $this->status === 'expired';
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }

    public function requiresReconciliation(): bool
    {
        return $this->status === 'reconciliation_required';
    }

    public function isOutstanding(): bool
    {
        return $this->active_subscription_key !== null;
    }

    public function hasValidActiveSubscriptionKey(): bool
    {
        return $this->active_subscription_key !== null
            && (int) $this->active_subscription_key
                === (int) $this->agency_subscription_id;
    }

    public function hasPassedExpiry(): bool
    {
        return $this->expires_at !== null
            && $this->expires_at->lessThanOrEqualTo(now());
    }

    public function isPaymentConfirmed(): bool
    {
        return $this->payment_status === 'paid'
            && $this->payment_confirmed_at !== null;
    }

    public function isSubscriptionActivated(): bool
    {
        return $this->subscription_activated_at !== null;
    }

    public function isAwaitingPaymentConfirmation(): bool
    {
        return $this->isCompleted()
            && !$this->isPaymentConfirmed();
    }

    public function isAwaitingActivation(): bool
    {
        return $this->isCompleted()
            && $this->isPaymentConfirmed()
            && !$this->isSubscriptionActivated();
    }

    public function isFinalised(): bool
    {
        if ($this->isOutstanding()) {
            return false;
        }

        if ($this->isCompleted()) {
            return $this->isPaymentConfirmed()
                && $this->isSubscriptionActivated();
        }

        return in_array(
            $this->status,
            ['expired', 'cancelled', 'failed'],
            true
        );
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

    public function hasStripeSession(): bool
    {
        return is_string(
            $this->stripe_checkout_session_id
        )
            && in_array(
                $this->stripe_mode,
                ['test', 'live'],
                true
            )
            && preg_match(
                '/^cs_' . $this->stripe_mode
                    . '_[A-Za-z0-9]+$/',
                $this->stripe_checkout_session_id
            ) === 1;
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
}
