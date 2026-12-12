<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Floor extends Model
{
    protected $fillable = ['branch_id', 'public_id', 'name', 'position'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
