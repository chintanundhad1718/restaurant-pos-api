<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Stock item of one branch. Stock only changes through stock movements and purchases.
 */
class Ingredient extends Model
{
    protected $fillable = ['branch_id', 'public_id', 'name', 'category', 'unit', 'stock', 'reorder_level', 'cost_per_unit', 'supplier_public_id'];

    protected function casts(): array
    {
        return ['stock' => 'float', 'reorder_level' => 'float', 'cost_per_unit' => 'float'];
    }
}
