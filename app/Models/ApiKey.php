<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApiKey extends Model
{
    use HasFactory;

    /**
     * Every scope an API key can carry. Scopes are required at creation;
     * keys issued before scopes existed were backfilled with all three.
     */
    public const SCOPES = ['read', 'write', 'sync'];

    protected $fillable = ['user_id', 'name', 'description', 'key', 'scopes', 'rate_limit_per_minute', 'last_used_at', 'expires_at'];

    protected $hidden = ['key'];

    protected $casts = [
        'scopes' => 'array',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function allows(string $scope): bool
    {
        // A null here can only be a row written outside the API (the request
        // rules and the backfill migration forbid it); fail closed.
        return in_array($scope, $this->scopes ?? [], true);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
