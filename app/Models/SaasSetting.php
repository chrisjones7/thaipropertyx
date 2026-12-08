<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaasSetting extends Model
{
    protected $fillable = [
        'setting_key',
        'setting_group',
        'label',
        'description',
        'value',
        'default_value',
        'value_type',
        'validation_rules',
        'is_editable',
        'is_active',
        'sort_order',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'json',
            'default_value' => 'json',
            'validation_rules' => 'array',
            'is_editable' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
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

    public function scopeEditable(Builder $query): Builder
    {
        return $query->where('is_editable', true);
    }

    public function scopeInGroup(
        Builder $query,
        string $group
    ): Builder {
        return $query->where('setting_group', $group);
    }

    public function scopeWithKey(
        Builder $query,
        string $key
    ): Builder {
        return $query->where('setting_key', $key);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query
            ->orderBy('setting_group')
            ->orderBy('sort_order')
            ->orderBy('label');
    }

    public function isActive(): bool
    {
        return $this->is_active;
    }

    public function isEditable(): bool
    {
        return $this->is_editable;
    }

    public function hasCustomValue(): bool
    {
        return $this->value !== null;
    }

    public function effectiveValue(): mixed
    {
        return $this->value ?? $this->default_value;
    }

    public function isBoolean(): bool
    {
        return $this->value_type === 'boolean';
    }

    public function isInteger(): bool
    {
        return $this->value_type === 'integer';
    }

    public function isDecimal(): bool
    {
        return $this->value_type === 'decimal';
    }

    public function isString(): bool
    {
        return $this->value_type === 'string';
    }

    public function isArray(): bool
    {
        return $this->value_type === 'array';
    }

    public function isObject(): bool
    {
        return $this->value_type === 'object';
    }
}

