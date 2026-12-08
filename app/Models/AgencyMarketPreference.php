<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgencyMarketPreference extends Model
{
    protected $fillable = [
        'agency_id',
        'scope',
        'country_id',
        'country_region_id',
        'country_locality_id',
        'selection_key',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(
            CountryRegion::class,
            'country_region_id'
        );
    }

    public function locality(): BelongsTo
    {
        return $this->belongsTo(
            CountryLocality::class,
            'country_locality_id'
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

    public function scopeForAgency(
        Builder $query,
        int $agencyId
    ): Builder {
        return $query->where('agency_id', $agencyId);
    }

    public function scopeWorldwide(Builder $query): Builder
    {
        return $query->where('scope', 'worldwide');
    }

    public function scopeCountries(Builder $query): Builder
    {
        return $query->where('scope', 'country');
    }

    public function scopeRegions(Builder $query): Builder
    {
        return $query->where('scope', 'region');
    }

    public function scopeLocalities(Builder $query): Builder
    {
        return $query->where('scope', 'locality');
    }

    public function scopeForCountry(
        Builder $query,
        int $countryId
    ): Builder {
        return $query->where('country_id', $countryId);
    }

    public function isActive(): bool
    {
        return $this->is_active;
    }

    public function isWorldwide(): bool
    {
        return $this->scope === 'worldwide';
    }

    public function isCountry(): bool
    {
        return $this->scope === 'country';
    }

    public function isRegion(): bool
    {
        return $this->scope === 'region';
    }

    public function isLocality(): bool
    {
        return $this->scope === 'locality';
    }

    public function displayName(): string
    {
        return match ($this->scope) {
            'worldwide' => 'Worldwide',

            'country' => $this->country?->name
                ?? 'Unknown country',

            'region' => $this->region !== null
                ? implode(', ', array_filter([
                    $this->region->name,
                    $this->country?->name,
                ]))
                : 'Unknown region',

            'locality' => $this->locality?->fullDisplayName()
                ?? 'Unknown locality',

            default => 'Unknown market',
        };
    }
}

