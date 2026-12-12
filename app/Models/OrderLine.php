<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One cart line. Name, price and tax class are a copy of the menu item when it was added.
 */
class OrderLine extends Model
{
    protected $fillable = [
        'order_id', 'public_id', 'position', 'item_public_id', 'name', 'diet', 'variant_id', 'variant_name',
        'addons', 'unit_price', 'qty', 'sent_qty', 'note', 'tax_class_public_id',
    ];

    protected function casts(): array
    {
        return ['addons' => 'array', 'unit_price' => 'float', 'qty' => 'integer', 'sent_qty' => 'integer'];
    }

    /** Line in the frontend CartLine shape. */
    public function toCartLine(): array
    {
        return [
            'lineId' => $this->public_id,
            'itemId' => $this->item_public_id,
            'name' => $this->name,
            'diet' => $this->diet,
            'variant' => $this->variant_id === null ? null : ['id' => $this->variant_id, 'name' => $this->variant_name],
            'addons' => $this->addons,
            'unitPrice' => $this->unit_price,
            'qty' => $this->qty,
            'sentQty' => $this->sent_qty,
            'note' => $this->note,
            'taxClassId' => $this->tax_class_public_id,
        ];
    }
}
