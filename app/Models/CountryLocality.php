<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CountryLocality extends Model
{
    protected $fillable = [
        'country_id',
        'country_region_id',
        'parent_id',
        'name',
        'local_name',
        'locality_type',
        'source',
        'source_id',
        'latitude',
        'longitude',
        'population',
        'is_active',
        'market_enabled',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'population' => 'integer',
            'is_active' => 'boolean',
            'market_enabled' => 'boolean',
        ];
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

    public function parent(): BelongsTo
    {
        return $this->belongsTo(
            self::class,
            'parent_id'
        );
    }

    public function children(): HasMany
    {
        return $this->hasMany(
            self::class,
            'parent_id'
        );
    }

    public function marketPreferences(): HasMany
    {
        return $this->hasMany(
            AgencyMarketPreference::class
        );
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeMarketEnabled(
        Builder $query
    ): Builder {
        return $query
            ->active()
            ->where('market_enabled', true)
            ->whereHas('country', function (Builder $query) {
                $query->marketEnabled();
            })
            ->where(function (Builder $query) {
                $query->whereNull('country_region_id')
                    ->orWhereHas(
                        'region',
                        function (Builder $query) {
                            $query->marketEnabled();
                        }
                    );
            });
    }

    public function scopeForCountry(
        Builder $query,
        int $countryId
    ): Builder {
        return $query->where('country_id', $countryId);
    }

    public function scopeForRegion(
        Builder $query,
        int $regionId
    ): Builder {
        return $query->where(
            'country_region_id',
            $regionId
        );
    }

    public function scopeRootLocalities(
        Builder $query
    ): Builder {
        return $query->whereNull('parent_id');
    }

    public function scopeForParent(
        Builder $query,
        int $parentId
    ): Builder {
        return $query->where('parent_id', $parentId);
    }

    public function scopeOfType(
        Builder $query,
        string $localityType
    ): Builder {
        return $query->where(
            'locality_type',
            $localityType
        );
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('name');
    }

    public function isActive(): bool
    {
        return $this->is_active;
    }

    public function isRootLocality(): bool
    {
        return $this->parent_id === null;
    }

    public function allowsMarketSelection(): bool
    {
        if (
            !$this->is_active
            || !$this->market_enabled
            || $this->country === null
            || !$this->country->allowsMarketSelection()
        ) {
            return false;
        }

        if ($this->country_region_id !== null) {
            return $this->region !== null
                && $this->region->allowsMarketSelection();
        }

        return true;
    }

    public function hasCoordinates(): bool
    {
        return $this->latitude !== null
            && $this->longitude !== null;
    }

    public function displayName(
        bool $preferLocalName = false
    ): string {
        if ($preferLocalName && !empty($this->local_name)) {
            return $this->local_name;
        }

        return $this->name;
    }

    public function fullDisplayName(
        bool $preferLocalName = false
    ): string {
        $parts = [
            $this->displayName($preferLocalName),
        ];

        if ($this->region !== null) {
            $parts[] = $this->region->displayName(
                $preferLocalName
            );
        }

        if ($this->country !== null) {
            $parts[] = $this->country->name;
        }

        return implode(', ', array_unique($parts));
    }
}

