<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use LogicException;

class SubscriptionEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'agency_id',
        'agency_subscription_id',
        'user_id',
        'event_uuid',
        'event_type',
        'event_category',
        'source',
        'external_event_id',
        'description',
        'previous_values',
        'new_values',
        'metadata',
        'amount',
        'currency',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'previous_values' => 'array',
            'new_values' => 'array',
            'metadata' => 'array',
            'amount' => 'decimal:4',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (SubscriptionEvent $event) {
            if (empty($event->event_uuid)) {
                $event->event_uuid = (string) Str::uuid();
            }

            if ($event->occurred_at === null) {
                $event->occurred_at = now();
            }
        });

        static::updating(function (SubscriptionEvent $event) {
            throw new LogicException(
                'Subscription audit events cannot be modified.'
            );
        });

        static::deleting(function (SubscriptionEvent $event) {
            throw new LogicException(
                'Subscription audit events cannot be deleted.'
            );
        });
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

    public function scopeOfType(
        Builder $query,
        string $eventType
    ): Builder {
        return $query->where('event_type', $eventType);
    }

    public function scopeOfCategory(
        Builder $query,
        string $category
    ): Builder {
        return $query->where('event_category', $category);
    }

    public function scopeFromSource(
        Builder $query,
        string $source
    ): Builder {
        return $query->where('source', $source);
    }

    public function scopeStripe(Builder $query): Builder
    {
        return $query->where('source', 'stripe');
    }

    public function scopeAdmin(Builder $query): Builder
    {
        return $query->where('source', 'admin');
    }

    public function scopeNewestFirst(Builder $query): Builder
    {
        return $query
            ->orderByDesc('occurred_at')
            ->orderByDesc('id');
    }

    public function isStripeEvent(): bool
    {
        return $this->source === 'stripe';
    }

    public function isAdminEvent(): bool
    {
        return $this->source === 'admin';
    }

    public function isSystemEvent(): bool
    {
        return $this->source === 'system';
    }

    public function hasFinancialAmount(): bool
    {
        return $this->amount !== null;
    }
}

