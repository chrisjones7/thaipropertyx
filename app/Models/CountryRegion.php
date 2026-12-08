<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CountryRegion extends Model
{
    protected $fillable = [
        'country_id',
        'parent_id',
        'name',
        'local_name',
        'iso_code',
        'region_type',
        'administrative_level',
        'source',
        'source_id',
        'latitude',
        'longitude',
        'is_active',
        'market_enabled',
    ];

    protected function casts(): array
    {
        return [
            'administrative_level' => 'integer',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'is_active' => 'boolean',
            'market_enabled' => 'boolean',
        ];
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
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

    public function localities(): HasMany
    {
        return $this->hasMany(CountryLocality::class);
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
            });
    }

    public function scopeForCountry(
        Builder $query,
        int $countryId
    ): Builder {
        return $query->where('country_id', $countryId);
    }

    public function scopeRootRegions(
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
        string $regionType
    ): Builder {
        return $query->where('region_type', $regionType);
    }

    public function scopeAtLevel(
        Builder $query,
        int $level
    ): Builder {
        return $query->where(
            'administrative_level',
            $level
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

    public function isRootRegion(): bool
    {
        return $this->parent_id === null;
    }

    public function allowsMarketSelection(): bool
    {
        return $this->is_active
            && $this->market_enabled
            && $this->country !== null
            && $this->country->allowsMarketSelection();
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
}

