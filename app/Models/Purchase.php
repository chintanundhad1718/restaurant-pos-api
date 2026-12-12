<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Goods received from a supplier. Recording it adds every line to stock.
 */
class Purchase extends Model
{
    protected $fillable = ['branch_id', 'public_id', 'number', 'supplier_public_id', 'supplier_name', 'invoice_no', 'date', 'lines', 'gst_rate', 'received_by', 'created_by'];

    protected function casts(): array
    {
        return ['date' => 'datetime', 'lines' => 'array', 'gst_rate' => 'float'];
    }
}
