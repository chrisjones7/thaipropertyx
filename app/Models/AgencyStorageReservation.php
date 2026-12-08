<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgencyStorageReservation extends Model
{
    protected $fillable = [
        'agency_id',
        'property_id',
        'property_media_id',
        'reservation_token',
        'source',
        'reserved_bytes',
        'actual_bytes',
        'status',
        'expires_at',
        'committed_at',
        'released_at',
        'failure_reason',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'reserved_bytes' => 'integer',
            'actual_bytes' => 'integer',
            'expires_at' => 'datetime',
            'committed_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function propertyMedia(): BelongsTo
    {
        return $this->belongsTo(
            PropertyMedia::class,
            'property_media_id'
        );
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->pending()
            ->where('expires_at', '>', now());
    }

    public function scopeExpiredPending(Builder $query): Builder
    {
        return $query
            ->pending()
            ->where('expires_at', '<=', now());
    }

    public function scopeCommitted(Builder $query): Builder
    {
        return $query->where('status', 'committed');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isCommitted(): bool
    {
        return $this->status === 'committed';
    }

    public function isReleased(): bool
    {
        return $this->status === 'released';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }

    public function isExpired(): bool
    {
        return $this->status === 'expired'
            || (
                $this->isPending()
                && $this->expires_at !== null
                && $this->expires_at->lessThanOrEqualTo(now())
            );
    }

    public function isActive(): bool
    {
        return $this->isPending()
            && $this->expires_at !== null
            && $this->expires_at->greaterThan(now());
    }

    public function isFinalised(): bool
    {
        return in_array(
            $this->status,
            ['committed', 'released', 'expired', 'failed'],
            true
        );
    }
}

