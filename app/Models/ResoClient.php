<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Passport\Passport;

class ResoClient extends Model
{
    protected $fillable = [
        'agency_id',
        'oauth_client_id',
        'status',
        'expires_at',
        'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function oauthClient(): BelongsTo
    {
        return $this->belongsTo(
            Passport::clientModel(),
            'oauth_client_id'
        );
    }

    public function isActive(): bool
    {
        return $this->status === 'active'
            && (
                $this->expires_at === null
                || $this->expires_at->isFuture()
            )
            && $this->agency?->status === 'active'
            && $this->oauthClient !== null
            && ! $this->oauthClient->revoked;
    }
}
