<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgencyResourceUsage extends Model
{
    protected $table = 'agency_resource_usage';

    protected $fillable = [
        'agency_id',
        'uploaded_properties_count',
        'received_properties_count',
        'storage_bytes',
        'reserved_storage_bytes',
        'managed_media_count',
        'connected_websites_count',
        'agency_users_count',
        'last_calculated_at',
        'last_reconciled_at',
    ];

    protected function casts(): array
    {
        return [
            'uploaded_properties_count' => 'integer',
            'received_properties_count' => 'integer',
            'storage_bytes' => 'integer',
            'reserved_storage_bytes' => 'integer',
            'managed_media_count' => 'integer',
            'connected_websites_count' => 'integer',
            'agency_users_count' => 'integer',
            'last_calculated_at' => 'datetime',
            'last_reconciled_at' => 'datetime',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function totalProperties(): int
    {
        return $this->uploaded_properties_count
            + $this->received_properties_count;
    }

    public function totalAllocatedStorageBytes(): int
    {
        return $this->storage_bytes
            + $this->reserved_storage_bytes;
    }

    public function storageMegabytes(): float
    {
        return round(
            $this->storage_bytes / 1048576,
            2
        );
    }

    public function storageGigabytes(): float
    {
        return round(
            $this->storage_bytes / 1073741824,
            2
        );
    }

    public function hasPendingStorageReservations(): bool
    {
        return $this->reserved_storage_bytes > 0;
    }

    public function hasBeenCalculated(): bool
    {
        return $this->last_calculated_at !== null;
    }

    public function hasBeenReconciled(): bool
    {
        return $this->last_reconciled_at !== null;
    }
}

