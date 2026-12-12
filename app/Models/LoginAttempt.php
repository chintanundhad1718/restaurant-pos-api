<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoginAttempt extends Model
{
    // The table only has created_at.
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'actor_id', 'identifier', 'method', 'succeeded', 'ip_address', 'user_agent'];

    protected function casts(): array
    {
        return ['succeeded' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
