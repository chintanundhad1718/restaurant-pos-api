<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One change of stock, with the reason. The sum of movements matches the stock.
 */
class StockMovement extends Model
{
    public $timestamps = false;

    protected $fillable = ['branch_id', 'public_id', 'ingredient_public_id', 'name', 'unit', 'change', 'reason', 'note', 'by_name', 'created_by', 'at'];

    protected function casts(): array
    {
        return ['change' => 'float', 'at' => 'datetime'];
    }
}
