<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A dine-in, takeaway or delivery order. "open" and "billing" orders are active.
 */
class Order extends Model
{
    public const ACTIVE = ['open', 'billing'];

    protected $fillable = [
        'branch_id', 'public_id', 'number', 'business_date', 'type', 'status', 'dining_table_id',
        'table_public_id', 'guests', 'waiter_code', 'customer_name', 'customer_phone', 'customer_address',
        'channel', 'discount_kind', 'discount_value', 'discount_reason', 'service_charge', 'held',
        'split_plan', 'cancel_reason', 'final_bill', 'version', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'business_date' => 'date:Y-m-d',
            'discount_value' => 'float',
            'service_charge' => 'boolean',
            'held' => 'boolean',
            'split_plan' => 'array',
            'final_bill' => 'array',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'dining_table_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class)->orderBy('position');
    }

    public function kots(): HasMany
    {
        return $this->hasMany(Kot::class)->orderBy('number')->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /** Discount in the frontend shape, or null. */
    public function discount(): ?array
    {
        if ($this->discount_kind === null) {
            return null;
        }

        return ['kind' => $this->discount_kind, 'value' => (float) $this->discount_value, 'reason' => (string) $this->discount_reason];
    }

    /** Money kept on the order: collected amounts minus refunds. Same as paidAmount() in the frontend. */
    public function paidAmount(): float
    {
        $sum = $this->payments
            ->whereIn('status', Payment::SETTLED)
            ->sum(fn (Payment $p) => $p->amount - $p->refunded_amount);

        return round($sum, 2);
    }

    /** Relations a full order response needs. */
    public const WITH = ['lines', 'kots', 'payments'];
}
