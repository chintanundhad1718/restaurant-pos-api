<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    /** Payments that were collected, including ones refunded later. */
    public const SETTLED = ['paid', 'partially_refunded', 'refunded'];

    protected $fillable = [
        'order_id', 'public_id', 'method', 'amount', 'tip', 'tendered', 'change_given', 'reference',
        'status', 'refunded_amount', 'cashier_id', 'cashier_name',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'tip' => 'float',
            'tendered' => 'float',
            'change_given' => 'float',
            'refunded_amount' => 'float',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
