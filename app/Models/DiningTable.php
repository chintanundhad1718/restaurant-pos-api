<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DiningTable extends Model
{
    protected $fillable = [
        'branch_id', 'floor_id', 'public_id', 'name', 'capacity', 'pos_x', 'pos_y', 'width', 'height', 'shape',
        'reservation_name', 'reservation_guests', 'reservation_time', 'reservation_phone',
    ];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'pos_x' => 'float',
            'pos_y' => 'float',
            'width' => 'float',
            'height' => 'float',
            'reservation_guests' => 'integer',
            'reservation_time' => 'datetime',
        ];
    }

    public function floor(): BelongsTo
    {
        return $this->belongsTo(Floor::class);
    }

    /** Remove the reservation fields. */
    public function clearReservation(): void
    {
        $this->forceFill([
            'reservation_name' => null,
            'reservation_guests' => null,
            'reservation_time' => null,
            'reservation_phone' => null,
        ]);
    }
}
