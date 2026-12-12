<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change of loyalty points of one customer.
 */
class LoyaltyEntry extends Model
{
    public $timestamps = false;

    protected $fillable = ['customer_id', 'public_id', 'points', 'reason', 'created_by', 'at'];

    protected function casts(): array
    {
        return ['points' => 'integer', 'at' => 'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
