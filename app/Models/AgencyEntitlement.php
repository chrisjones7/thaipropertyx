<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgencyEntitlement extends Model
{
    protected $fillable = [
        'agency_id',
        'uploaded_properties_mode',
        'max_uploaded_properties',
        'received_properties_mode',
        'max_received_properties',
        'storage_mode',
        'max_storage_bytes',
        'images_per_property_mode',
        'max_images_per_property',
        'connected_websites_mode',
        'max_connected_websites',
        'agency_users_mode',
        'max_agency_users',
        'reso_access_mode',
        'expires_at',
        'admin_notes',
        'created_by',
        'updated_by',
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
            'expires_at' => 'datetime',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeEffective(Builder $query): Builder
    {
        return $query->where(function (Builder $query) {
            $query->whereNull('expires_at')
                ->orWhere('expires_at', '>', now());
        });
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null
            && $this->expires_at->lessThanOrEqualTo(now());
    }

    public function isEffective(): bool
    {
        return !$this->isExpired();
    }

    public function hasNoExpiry(): bool
    {
        return $this->expires_at === null;
    }

    public function hasUnlimitedUploadedProperties(): bool
    {
        return $this->isEffective()
            && $this->uploaded_properties_mode === 'unlimited';
    }

    public function hasUnlimitedReceivedProperties(): bool
    {
        return $this->isEffective()
            && $this->received_properties_mode === 'unlimited';
    }

    public function hasUnlimitedStorage(): bool
    {
        return $this->isEffective()
            && $this->storage_mode === 'unlimited';
    }

    public function hasUnlimitedImagesPerProperty(): bool
    {
        return $this->isEffective()
            && $this->images_per_property_mode === 'unlimited';
    }

    public function hasUnlimitedConnectedWebsites(): bool
    {
        return $this->isEffective()
            && $this->connected_websites_mode === 'unlimited';
    }

    public function hasUnlimitedAgencyUsers(): bool
    {
        return $this->isEffective()
            && $this->agency_users_mode === 'unlimited';
    }
}

