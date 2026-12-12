<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Cash drawer shift of one terminal. Open while ended_at is null.
 */
class CashShift extends Model
{
    public $timestamps = false;

    protected $fillable = ['branch_id', 'terminal', 'opening_cash', 'started_at', 'ended_at', 'started_by', 'ended_by'];

    protected function casts(): array
    {
        return ['opening_cash' => 'float', 'started_at' => 'datetime', 'ended_at' => 'datetime'];
    }
}
