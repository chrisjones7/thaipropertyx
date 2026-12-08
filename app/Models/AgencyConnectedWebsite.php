<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgencyConnectedWebsite extends Model
{
    protected $fillable = [
        'agency_id',
        'api_client_id',
        'website_uuid',
        'name',
        'website_url',
        'website_host',
        'website_key',
        'platform',
        'integration_type',
        'platform_version',
        'theme_name',
        'theme_version',
        'plugin_version',
        'registration_method',
        'status',
        'upload_enabled',
        'download_enabled',
        'verified_at',
        'connected_at',
        'last_seen_at',
        'last_upload_at',
        'last_download_at',
        'disconnected_at',
        'admin_notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'upload_enabled' => 'boolean',
            'download_enabled' => 'boolean',
            'verified_at' => 'datetime',
            'connected_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_upload_at' => 'datetime',
            'last_download_at' => 'datetime',
            'disconnected_at' => 'datetime',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function apiClient(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class);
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
        return $query->where('status', 'active');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function scopeVerified(Builder $query): Builder
    {
        return $query->whereNotNull('verified_at');
    }

    public function scopeWordPress(Builder $query): Builder
    {
        return $query->where('platform', 'wordpress');
    }

    public function scopeIntegration(
        Builder $query,
        string $integrationType
    ): Builder {
        return $query->where(
            'integration_type',
            $integrationType
        );
    }

    public function scopeUploadEnabled(Builder $query): Builder
    {
        return $query
            ->active()
            ->verified()
            ->where('upload_enabled', true);
    }

    public function scopeDownloadEnabled(Builder $query): Builder
    {
        return $query
            ->active()
            ->verified()
            ->where('download_enabled', true);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }

    public function isDisconnected(): bool
    {
        return $this->status === 'disconnected';
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    public function isWordPress(): bool
    {
        return $this->platform === 'wordpress';
    }

    public function isHouzez(): bool
    {
        return $this->integration_type === 'houzez';
    }

    public function isRealEstate7(): bool
    {
        return $this->integration_type === 'real_estate_7';
    }

    public function isManual(): bool
    {
        return $this->registration_method === 'manual';
    }

    public function isSelfService(): bool
    {
        return $this->registration_method === 'self_service';
    }

    public function isLegacy(): bool
    {
        return $this->registration_method === 'legacy';
    }

    public function canUpload(): bool
    {
        return $this->isActive()
            && $this->isVerified()
            && $this->upload_enabled;
    }

    public function canDownload(): bool
    {
        return $this->isActive()
            && $this->isVerified()
            && $this->download_enabled;
    }
}

