<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Country extends Model
{
    protected $fillable = [
        'iso_alpha2',
        'iso_alpha3',
        'iso_numeric',
        'name',
        'official_name',
        'is_active',
        'registration_enabled',
        'market_enabled',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'registration_enabled' => 'boolean',
            'market_enabled' => 'boolean',
        ];
    }

    public function regions(): HasMany
    {
        return $this->hasMany(CountryRegion::class);
    }

    public function localities(): HasMany
    {
        return $this->hasMany(CountryLocality::class);
    }

    public function marketPreferences(): HasMany
    {
        return $this->hasMany(AgencyMarketPreference::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeRegistrationEnabled(
        Builder $query
    ): Builder {
        return $query
            ->active()
            ->where('registration_enabled', true);
    }

    public function scopeMarketEnabled(
        Builder $query
    ): Builder {
        return $query
            ->active()
            ->where('market_enabled', true);
    }

    public function scopeByIsoAlpha2(
        Builder $query,
        string $code
    ): Builder {
        return $query->where(
            'iso_alpha2',
            strtoupper(trim($code))
        );
    }

    public function scopeByIsoAlpha3(
        Builder $query,
        string $code
    ): Builder {
        return $query->where(
            'iso_alpha3',
            strtoupper(trim($code))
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

    public function allowsRegistration(): bool
    {
        return $this->is_active
            && $this->registration_enabled;
    }

    public function allowsMarketSelection(): bool
    {
        return $this->is_active
            && $this->market_enabled;
    }

    public function displayName(): string
    {
        return $this->name;
    }
}

