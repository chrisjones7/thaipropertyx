<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ApiClient extends Model
{
    use HasFactory;

    public const CONNECTOR_HOUZEZ = 'houzez';

    public const CONNECTOR_REAL_ESTATE_7 = 'real_estate_7';

    protected $fillable = [
        'agency_id',
        'name',
        'client_id',
        'secret_hash',
        'status',
        'connector_type',
        'last_used_at',
        'expires_at',
    ];

    protected $attributes = [
        'connector_type' => self::CONNECTOR_HOUZEZ,
    ];

    protected $hidden = [
        'secret_hash',
    ];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function agency()
    {
        return $this->belongsTo(Agency::class);
    }
}

