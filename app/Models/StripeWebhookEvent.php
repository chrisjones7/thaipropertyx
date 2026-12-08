<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StripeWebhookEvent extends Model
{
    protected $fillable = [
        'stripe_event_id',
        'stripe_mode',
        'event_type',
        'api_version',
        'stripe_object_id',
        'stripe_object_type',
        'stripe_customer_id',
        'stripe_subscription_id',
        'stripe_invoice_id',
        'agency_id',
        'agency_subscription_id',
        'stripe_checkout_attempt_id',
        'status',
        'processing_attempts',
        'delivery_count',
        'processing_token',
        'payload',
        'payload_hash',
        'signature_verified_at',
        'stripe_created_at',
        'received_at',
        'last_received_at',
        'processing_started_at',
        'processing_expires_at',
        'last_attempted_at',
        'next_retry_at',
        'processed_at',
        'failed_at',
        'ignored_at',
        'payload_purged_at',
        'failure_code',
        'failure_reason',
        'ignored_reason',
        'processing_result',
    ];

    protected $hidden = [
        'payload',
        'payload_hash',
        'processing_token',
        'failure_reason',
        'processing_result',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted',
            'processing_attempts' => 'integer',
            'delivery_count' => 'integer',
            'processing_result' => 'array',
            'signature_verified_at' => 'datetime',
            'stripe_created_at' => 'datetime',
            'received_at' => 'datetime',
            'last_received_at' => 'datetime',
            'processing_started_at' => 'datetime',
            'processing_expires_at' => 'datetime',
            'last_attempted_at' => 'datetime',
            'next_retry_at' => 'datetime',
            'processed_at' => 'datetime',
            'failed_at' => 'datetime',
            'ignored_at' => 'datetime',
            'payload_purged_at' => 'datetime',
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

    public function checkoutAttempt(): BelongsTo
    {
        return $this->belongsTo(
            StripeCheckoutAttempt::class,
            'stripe_checkout_attempt_id'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Query scopes
    |--------------------------------------------------------------------------
    */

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

    public function scopeEventType(
        Builder $query,
        string $eventType
    ): Builder {
        return $query->where('event_type', $eventType);
    }

    public function scopePending(
        Builder $query
    ): Builder {
        return $query->where('status', 'pending');
    }

    public function scopeProcessing(
        Builder $query
    ): Builder {
        return $query->where('status', 'processing');
    }

    public function scopeProcessed(
        Builder $query
    ): Builder {
        return $query->where('status', 'processed');
    }

    public function scopeFailed(
        Builder $query
    ): Builder {
        return $query->where('status', 'failed');
    }

    public function scopeIgnored(
        Builder $query
    ): Builder {
        return $query->where('status', 'ignored');
    }

    public function scopeFinalised(
        Builder $query
    ): Builder {
        return $query->whereIn('status', [
            'processed',
            'ignored',
        ]);
    }

    public function scopeWithPayload(
        Builder $query
    ): Builder {
        return $query
            ->whereNotNull('payload')
            ->whereNull('payload_purged_at');
    }

    public function scopeRetryDue(
        Builder $query
    ): Builder {
        return $query
            ->where('status', 'failed')
            ->whereNotNull('next_retry_at')
            ->where('next_retry_at', '<=', now())
            ->whereNotNull('payload')
            ->whereNull('payload_purged_at');
    }

    public function scopeProcessingExpired(
        Builder $query
    ): Builder {
        return $query
            ->where('status', 'processing')
            ->whereNotNull('processing_expires_at')
            ->where(
                'processing_expires_at',
                '<=',
                now()
            );
    }

    public function scopeReadyForProcessing(
        Builder $query
    ): Builder {
        return $query
            ->whereNotNull('payload')
            ->whereNull('payload_purged_at')
            ->whereNotNull('signature_verified_at')
            ->where(function (Builder $query) {
                $query
                    ->where(function (Builder $query) {
                        $query
                            ->where('status', 'pending')
                            ->where(function (Builder $query) {
                                $query
                                    ->whereNull('next_retry_at')
                                    ->orWhere(
                                        'next_retry_at',
                                        '<=',
                                        now()
                                    );
                            });
                    })
                    ->orWhere(function (Builder $query) {
                        $query
                            ->where('status', 'failed')
                            ->whereNotNull('next_retry_at')
                            ->where(
                                'next_retry_at',
                                '<=',
                                now()
                            );
                    })
                    ->orWhere(function (Builder $query) {
                        $query
                            ->where('status', 'processing')
                            ->whereNotNull(
                                'processing_expires_at'
                            )
                            ->where(
                                'processing_expires_at',
                                '<=',
                                now()
                            );
                    });
            });
    }

    public function scopeOldestFirst(
        Builder $query
    ): Builder {
        return $query
            ->orderBy('received_at')
            ->orderBy('id');
    }

    public function scopeNewestFirst(
        Builder $query
    ): Builder {
        return $query
            ->orderByDesc('received_at')
            ->orderByDesc('id');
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

    public function isProcessed(): bool
    {
        return $this->status === 'processed';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }

    public function isIgnored(): bool
    {
        return $this->status === 'ignored';
    }

    public function isFinalised(): bool
    {
        return $this->isProcessed()
            || $this->isIgnored();
    }

    public function isSignatureVerified(): bool
    {
        return $this->signature_verified_at !== null;
    }

    public function isDuplicateDelivery(): bool
    {
        return $this->delivery_count > 1;
    }

    /*
    |--------------------------------------------------------------------------
    | Stripe environment helpers
    |--------------------------------------------------------------------------
    */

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

    public function hasStripeEventId(): bool
    {
        return is_string($this->stripe_event_id)
            && str_starts_with(
                $this->stripe_event_id,
                'evt_'
            )
            && strlen($this->stripe_event_id) > 4;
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

    public function hasStripeInvoice(): bool
    {
        return is_string($this->stripe_invoice_id)
            && str_starts_with(
                $this->stripe_invoice_id,
                'in_'
            )
            && strlen($this->stripe_invoice_id) > 3;
    }

    /*
    |--------------------------------------------------------------------------
    | Processing and retry helpers
    |--------------------------------------------------------------------------
    */

    public function hasProcessingExpired(): bool
    {
        return $this->isProcessing()
            && $this->processing_expires_at !== null
            && $this->processing_expires_at
                ->lessThanOrEqualTo(now());
    }

    public function hasActiveProcessingLease(): bool
    {
        return $this->isProcessing()
            && is_string($this->processing_token)
            && $this->processing_token !== ''
            && $this->processing_expires_at !== null
            && $this->processing_expires_at
                ->greaterThan(now());
    }

    public function matchesProcessingToken(
        string $token
    ): bool {
        return $token !== ''
            && is_string($this->processing_token)
            && hash_equals(
                $this->processing_token,
                $token
            );
    }

    public function ownsProcessingLease(
        string $token
    ): bool {
        return $this->hasActiveProcessingLease()
            && $this->matchesProcessingToken($token);
    }

    public function isRetryDue(): bool
    {
        return $this->isFailed()
            && $this->next_retry_at !== null
            && $this->next_retry_at
                ->lessThanOrEqualTo(now())
            && $this->hasPayload();
    }

    public function hasReachedAttemptLimit(
        int $maximumAttempts
    ): bool {
        if ($maximumAttempts < 1) {
            throw new \InvalidArgumentException(
                'Maximum processing attempts must be positive.'
            );
        }

        return $this->processing_attempts
            >= $maximumAttempts;
    }

    public function canBeProcessed(
        int $maximumAttempts
    ): bool {
        if (
            !$this->isSignatureVerified()
            || !$this->hasPayload()
            || !$this->hasStripeEventId()
            || !in_array(
                $this->stripe_mode,
                ['test', 'live'],
                true
            )
            || $this->isFinalised()
            || $this->hasReachedAttemptLimit(
                $maximumAttempts
            )
        ) {
            return false;
        }

        if ($this->isPending()) {
            return $this->next_retry_at === null
                || $this->next_retry_at
                    ->lessThanOrEqualTo(now());
        }

        if ($this->isFailed()) {
            return $this->isRetryDue();
        }

        return $this->hasProcessingExpired();
    }

    /*
    |--------------------------------------------------------------------------
    | Payload helpers
    |--------------------------------------------------------------------------
    */

    public function hasPayload(): bool
    {
        return $this->payload_purged_at === null
            && is_string($this->payload)
            && $this->payload !== '';
    }

    public function isPayloadPurged(): bool
    {
        return $this->payload_purged_at !== null;
    }

    public function verifyPayloadIntegrity(): bool
    {
        if (
            !$this->hasPayload()
            || !is_string($this->payload_hash)
            || strlen($this->payload_hash) !== 64
        ) {
            return false;
        }

        return hash_equals(
            $this->payload_hash,
            hash('sha256', $this->payload)
        );
    }

    public function getDecodedPayload(): array
    {
        if (!$this->verifyPayloadIntegrity()) {
            throw new \RuntimeException(
                'Webhook payload is unavailable or invalid.'
            );
        }

        $payload = json_decode(
            $this->payload,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (!is_array($payload)) {
            throw new \RuntimeException(
                'Invalid Stripe webhook payload structure.'
            );
        }

        return $payload;
    }

    public function canPurgePayload(): bool
    {
        return $this->isFinalised()
            && !$this->hasActiveProcessingLease()
            && $this->hasPayload();
    }
}

