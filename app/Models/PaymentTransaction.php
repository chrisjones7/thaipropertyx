<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

class PaymentTransaction extends Model
{
    protected $fillable = [
        'transaction_uuid',
        'agency_id',
        'agency_subscription_id',
        'subscription_plan_price_id',
        'stripe_checkout_attempt_id',
        'stripe_webhook_event_id',
        'parent_transaction_id',
        'transaction_type',
        'payment_method',
        'source',
        'status',
        'billing_interval',
        'currency',
        'amount',
        'fee_amount',
        'net_amount',
        'settlement_currency',
        'settlement_amount',
        'exchange_rate',
        'billing_period_starts_at',
        'billing_period_ends_at',
        'due_at',
        'stripe_mode',
        'stripe_customer_id',
        'stripe_subscription_id',
        'stripe_invoice_id',
        'stripe_payment_intent_id',
        'stripe_charge_id',
        'stripe_refund_id',
        'stripe_dispute_id',
        'stripe_balance_transaction_id',
        'idempotency_key',
        'payment_reference',
        'external_reference',
        'description',
        'customer_notes',
        'admin_notes',
        'failure_code',
        'failure_reason',
        'initiated_at',
        'processed_at',
        'succeeded_at',
        'failed_at',
        'cancelled_at',
        'reconciled_at',
        'created_by',
        'updated_by',
        'confirmed_by',
        'confirmed_at',
        'metadata',
    ];

    protected $hidden = [
        'idempotency_key',
        'admin_notes',
        'failure_reason',
        'metadata',
        'stripe_customer_id',
        'stripe_subscription_id',
        'stripe_invoice_id',
        'stripe_payment_intent_id',
        'stripe_charge_id',
        'stripe_refund_id',
        'stripe_dispute_id',
        'stripe_balance_transaction_id',
        'stripe_webhook_event_id',
        'stripe_checkout_attempt_id',
        'fee_amount',
        'net_amount',
        'settlement_currency',
        'settlement_amount',
        'exchange_rate',
        'created_by',
        'updated_by',
        'confirmed_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:4',
            'fee_amount' => 'decimal:4',
            'net_amount' => 'decimal:4',
            'settlement_amount' => 'decimal:4',
            'exchange_rate' => 'decimal:12',
            'metadata' => 'array',
            'billing_period_starts_at' => 'datetime',
            'billing_period_ends_at' => 'datetime',
            'due_at' => 'datetime',
            'initiated_at' => 'datetime',
            'processed_at' => 'datetime',
            'succeeded_at' => 'datetime',
            'failed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'reconciled_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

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

    public function checkoutAttempt(): BelongsTo
    {
        return $this->belongsTo(
            StripeCheckoutAttempt::class,
            'stripe_checkout_attempt_id'
        );
    }

    public function webhookEvent(): BelongsTo
    {
        return $this->belongsTo(
            StripeWebhookEvent::class,
            'stripe_webhook_event_id'
        );
    }

    public function parentTransaction(): BelongsTo
    {
        return $this->belongsTo(
            self::class,
            'parent_transaction_id'
        );
    }

    public function relatedTransactions(): HasMany
    {
        return $this->hasMany(
            self::class,
            'parent_transaction_id'
        );
    }

    public function refunds(): HasMany
    {
        return $this->relatedTransactions()
            ->where('transaction_type', 'refund');
    }

    public function chargebacks(): HasMany
    {
        return $this->relatedTransactions()
            ->where('transaction_type', 'chargeback');
    }

    public function chargebackReversals(): HasMany
    {
        return $this->relatedTransactions()
            ->where(
                'transaction_type',
                'chargeback_reversal'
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

    public function settlementCurrency(): BelongsTo
    {
        return $this->belongsTo(
            Currency::class,
            'settlement_currency',
            'iso_code'
        );
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'updated_by'
        );
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'confirmed_by'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Ownership query scopes
    |--------------------------------------------------------------------------
    */

    public function scopeForAgency(
        Builder $query,
        int $agencyId
    ): Builder {
        return $query->where(
            'agency_id',
            $agencyId
        );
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

    public function scopeForCurrency(
        Builder $query,
        string $currency
    ): Builder {
        $currency = strtoupper(trim($currency));

        if (
            preg_match(
                '/^[A-Z]{3}$/',
                $currency
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid currency code.'
            );
        }

        return $query->where(
            'currency',
            $currency
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Transaction classification scopes
    |--------------------------------------------------------------------------
    */

    public function scopePayments(
        Builder $query
    ): Builder {
        return $query->where(
            'transaction_type',
            'payment'
        );
    }

    public function scopeRefunds(
        Builder $query
    ): Builder {
        return $query->where(
            'transaction_type',
            'refund'
        );
    }

    public function scopeChargebacks(
        Builder $query
    ): Builder {
        return $query->where(
            'transaction_type',
            'chargeback'
        );
    }

    public function scopeChargebackReversals(
        Builder $query
    ): Builder {
        return $query->where(
            'transaction_type',
            'chargeback_reversal'
        );
    }

    public function scopeAdjustments(
        Builder $query
    ): Builder {
        return $query->where(
            'transaction_type',
            'adjustment'
        );
    }

    public function scopeStripePayments(
        Builder $query
    ): Builder {
        return $query->where(
            'payment_method',
            'stripe'
        );
    }

    public function scopeManualPayments(
        Builder $query
    ): Builder {
        return $query
            ->whereIn('payment_method', [
                'bank_transfer',
                'cash',
                'cheque',
                'other',
            ])
            ->whereNull('stripe_mode');
    }

    /*
    |--------------------------------------------------------------------------
    | Status query scopes
    |--------------------------------------------------------------------------
    */

    public function scopePending(
        Builder $query
    ): Builder {
        return $query->where(
            'status',
            'pending'
        );
    }

    public function scopeProcessing(
        Builder $query
    ): Builder {
        return $query->where(
            'status',
            'processing'
        );
    }

    public function scopeSucceeded(
        Builder $query
    ): Builder {
        return $query->where(
            'status',
            'succeeded'
        );
    }

    public function scopeFailed(
        Builder $query
    ): Builder {
        return $query->where(
            'status',
            'failed'
        );
    }

    public function scopeCancelled(
        Builder $query
    ): Builder {
        return $query->where(
            'status',
            'cancelled'
        );
    }

    public function scopeOutstanding(
        Builder $query
    ): Builder {
        return $query->whereIn(
            'status',
            [
                'pending',
                'processing',
            ]
        );
    }

    public function scopeConfirmed(
        Builder $query
    ): Builder {
        return $query
            ->where('status', 'succeeded')
            ->whereNotNull('confirmed_at');
    }

    public function scopeReconciled(
        Builder $query
    ): Builder {
        return $query->whereNotNull(
            'reconciled_at'
        );
    }

    public function scopeUnreconciled(
        Builder $query
    ): Builder {
        return $query
            ->where('status', 'succeeded')
            ->whereNull('reconciled_at');
    }

    /*
    |--------------------------------------------------------------------------
    | Stripe environment scopes
    |--------------------------------------------------------------------------
    */

    public function scopeStripeMode(
        Builder $query,
        string $mode
    ): Builder {
        if (!in_array($mode, ['test', 'live'], true)) {
            throw new InvalidArgumentException(
                'Invalid Stripe mode.'
            );
        }

        return $query
            ->where('payment_method', 'stripe')
            ->where('stripe_mode', $mode);
    }

    public function scopeTestTransactions(
        Builder $query
    ): Builder {
        return $query->stripeMode('test');
    }

    public function scopeLiveTransactions(
        Builder $query
    ): Builder {
        return $query->stripeMode('live');
    }

    /*
     * Include real Stripe transactions and manual payments.
     * Exclude Stripe test transactions from financial reporting.
     */

    public function scopeRealTransactions(
        Builder $query
    ): Builder {
        return $query->where(
            function (Builder $query) {
                $query
                    ->where(function (Builder $query) {
                        $query
                            ->where(
                                'payment_method',
                                'stripe'
                            )
                            ->where(
                                'stripe_mode',
                                'live'
                            );
                    })
                    ->orWhere(function (Builder $query) {
                        $query
                            ->whereIn(
                                'payment_method',
                                [
                                    'bank_transfer',
                                    'cash',
                                    'cheque',
                                    'other',
                                ]
                            )
                            ->whereNull('stripe_mode');
                    });
            }
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Billing and date scopes
    |--------------------------------------------------------------------------
    */

    public function scopeMonthly(
        Builder $query
    ): Builder {
        return $query->where(
            'billing_interval',
            'monthly'
        );
    }

    public function scopeAnnual(
        Builder $query
    ): Builder {
        return $query->where(
            'billing_interval',
            'annual'
        );
    }

    public function scopePastDue(
        Builder $query
    ): Builder {
        return $query
            ->where('transaction_type', 'payment')
            ->whereIn('status', [
                'pending',
                'processing',
                'failed',
            ])
            ->whereNotNull('due_at')
            ->where('due_at', '<', now());
    }

    public function scopeNewestFirst(
        Builder $query
    ): Builder {
        return $query
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    public function scopeOldestFirst(
        Builder $query
    ): Builder {
        return $query
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /*
    |--------------------------------------------------------------------------
    | Transaction classification helpers
    |--------------------------------------------------------------------------
    */

    public function isPayment(): bool
    {
        return $this->transaction_type === 'payment';
    }

    public function isRefund(): bool
    {
        return $this->transaction_type === 'refund';
    }

    public function isChargeback(): bool
    {
        return $this->transaction_type === 'chargeback';
    }

    public function isChargebackReversal(): bool
    {
        return $this->transaction_type
            === 'chargeback_reversal';
    }

    public function isAdjustment(): bool
    {
        return $this->transaction_type === 'adjustment';
    }

    public function isStripePayment(): bool
    {
        return $this->payment_method === 'stripe';
    }

    public function isManualPayment(): bool
    {
        return in_array(
            $this->payment_method,
            [
                'bank_transfer',
                'cash',
                'cheque',
                'other',
            ],
            true
        ) && $this->stripe_mode === null;
    }

    public function isBankTransfer(): bool
    {
        return $this->payment_method === 'bank_transfer';
    }

    public function isMonthly(): bool
    {
        return $this->billing_interval === 'monthly';
    }

    public function isAnnual(): bool
    {
        return $this->billing_interval === 'annual';
    }

    /*
    |--------------------------------------------------------------------------
    | Status helpers
    |--------------------------------------------------------------------------
    */

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isProcessing(): bool
    {
        return $this->status === 'processing';
    }

    public function isSucceeded(): bool
    {
        return $this->status === 'succeeded';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function isOutstanding(): bool
    {
        return $this->isPending()
            || $this->isProcessing();
    }

    public function isConfirmed(): bool
    {
        return $this->isSucceeded()
            && $this->confirmed_at !== null;
    }

    public function isReconciled(): bool
    {
        return $this->reconciled_at !== null;
    }

    public function isPastDue(): bool
    {
        return $this->isPayment()
            && in_array(
                $this->status,
                [
                    'pending',
                    'processing',
                    'failed',
                ],
                true
            )
            && $this->due_at !== null
            && $this->due_at->lessThan(now());
    }

    public function hasParentTransaction(): bool
    {
        return $this->parent_transaction_id !== null;
    }

    /*
    |--------------------------------------------------------------------------
    | Stripe environment helpers
    |--------------------------------------------------------------------------
    */

    public function isStripeTestMode(): bool
    {
        return $this->isStripePayment()
            && $this->stripe_mode === 'test';
    }

    public function isStripeLiveMode(): bool
    {
        return $this->isStripePayment()
            && $this->stripe_mode === 'live';
    }

    public function matchesStripeMode(
        string $mode
    ): bool {
        return $this->isStripePayment()
            && in_array(
                $mode,
                ['test', 'live'],
                true
            )
            && $this->stripe_mode === $mode;
    }

    public function isRealTransaction(): bool
    {
        return $this->isStripeLiveMode()
            || $this->isManualPayment();
    }

    /*
    |--------------------------------------------------------------------------
    | Stripe identifier helpers
    |--------------------------------------------------------------------------
    */

    public function hasStripeCustomer(): bool
    {
        return $this->hasIdentifier(
            $this->stripe_customer_id,
            'cus_'
        );
    }

    public function hasStripeSubscription(): bool
    {
        return $this->hasIdentifier(
            $this->stripe_subscription_id,
            'sub_'
        );
    }

    public function hasStripeInvoice(): bool
    {
        return $this->hasIdentifier(
            $this->stripe_invoice_id,
            'in_'
        );
    }

    public function hasStripePaymentIntent(): bool
    {
        return $this->hasIdentifier(
            $this->stripe_payment_intent_id,
            'pi_'
        );
    }

    public function hasStripeCharge(): bool
    {
        return $this->hasIdentifier(
            $this->stripe_charge_id,
            'ch_'
        );
    }

    public function hasStripeRefund(): bool
    {
        return $this->hasIdentifier(
            $this->stripe_refund_id,
            're_'
        );
    }

    public function hasStripeDispute(): bool
    {
        return $this->hasIdentifier(
            $this->stripe_dispute_id,
            'dp_'
        );
    }

    public function hasStripeBalanceTransaction(): bool
    {
        return $this->hasIdentifier(
            $this->stripe_balance_transaction_id,
            'txn_'
        );
    }

    private function hasIdentifier(
        mixed $value,
        string $prefix
    ): bool {
        return is_string($value)
            && str_starts_with($value, $prefix)
            && strlen($value) > strlen($prefix);
    }

    /*
    |--------------------------------------------------------------------------
    | Financial helpers
    |--------------------------------------------------------------------------
    */

    public function hasPositiveAmount(): bool
    {
        return is_string($this->amount)
            && preg_match(
                '/^\d{1,12}\.\d{4}$/',
                $this->amount
            ) === 1
            && preg_match(
                '/^0+\.0+$/',
                $this->amount
            ) !== 1;
    }

    public function hasValidCurrencyCode(): bool
    {
        return is_string($this->currency)
            && preg_match(
                '/^[A-Z]{3}$/',
                $this->currency
            ) === 1;
    }

    public function hasSettlementDetails(): bool
    {
        return $this->settlement_currency !== null
            && $this->settlement_amount !== null;
    }

    public function hasProcessingFees(): bool
    {
        return $this->fee_amount !== null;
    }

    public function hasNetAmount(): bool
    {
        return $this->net_amount !== null;
    }

    /*
     * Financial direction is from the TPX merchant's
     * perspective. Adjustments require an explicit
     * direction to be defined by the financial service.
     */

    public function getFinancialDirection(): string
    {
        return match ($this->transaction_type) {
            'payment',
            'chargeback_reversal' => 'credit',

            'refund',
            'chargeback' => 'debit',

            default => 'undetermined',
        };
    }

    public function isCredit(): bool
    {
        return $this->getFinancialDirection()
            === 'credit';
    }

    public function isDebit(): bool
    {
        return $this->getFinancialDirection()
            === 'debit';
    }

    public function isEligibleForRefundReview(): bool
    {
        return $this->isPayment()
            && $this->isSucceeded()
            && $this->hasPositiveAmount()
            && $this->isRealTransaction();
    }

    /*
    |--------------------------------------------------------------------------
    | Display helpers
    |--------------------------------------------------------------------------
    */

    public function getTransactionTypeLabel(): string
    {
        return match ($this->transaction_type) {
            'payment' => 'Payment',
            'refund' => 'Refund',
            'chargeback' => 'Chargeback',
            'chargeback_reversal' => 'Chargeback reversal',
            'adjustment' => 'Adjustment',
            default => 'Unknown transaction',
        };
    }

    public function getPaymentMethodLabel(): string
    {
        return match ($this->payment_method) {
            'stripe' => 'Stripe',
            'bank_transfer' => 'Bank transfer',
            'cash' => 'Cash',
            'cheque' => 'Cheque',
            'other' => 'Other',
            default => 'Unknown payment method',
        };
    }

    public function getStatusLabel(): string
    {
        return match ($this->status) {
            'pending' => 'Pending',
            'processing' => 'Processing',
            'succeeded' => 'Successful',
            'failed' => 'Failed',
            'cancelled' => 'Cancelled',
            default => 'Unknown status',
        };
    }

    public function getBillingIntervalLabel(): string
    {
        return match ($this->billing_interval) {
            'monthly' => 'Monthly',
            'annual' => 'Annual',
            'none' => 'Not applicable',
            default => 'Unknown billing interval',
        };
    }
}

