<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Kitchen order ticket. Status flow: new -> accepted -> preparing -> ready -> served.
 */
class Kot extends Model
{
    public const FLOW = ['new', 'accepted', 'preparing', 'ready', 'served'];

    /** Time column set when the ticket reaches each status. */
    public const TIME_FIELD = ['accepted' => 'accepted_at', 'preparing' => 'started_at', 'ready' => 'ready_at', 'served' => 'served_at'];

    protected $fillable = [
        'order_id', 'public_id', 'number', 'status', 'priority', 'is_void', 'items',
        'accepted_at', 'started_at', 'ready_at', 'served_at', 'created_at',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'priority' => 'boolean',
            'is_void' => 'boolean',
            'items' => 'array',
            'accepted_at' => 'datetime',
            'started_at' => 'datetime',
            'ready_at' => 'datetime',
            'served_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
