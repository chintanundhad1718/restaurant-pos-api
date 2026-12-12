<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One clock in (and clock out) of a staff member.
 */
class Attendance extends Model
{
    protected $table = 'attendance';

    public $timestamps = false;

    protected $fillable = ['public_id', 'user_id', 'branch_id', 'clock_in', 'clock_out'];

    protected function casts(): array
    {
        return ['clock_in' => 'datetime', 'clock_out' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
