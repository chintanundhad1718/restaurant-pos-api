<?php

namespace App\Support;

use App\Models\Kot;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PosNotification;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Orders, KOTs, payments and notifications in the exact shape of the frontend
 * types (src/types/pos.ts and src/types/restaurant.ts). Used by the API
 * responses and by the live update events, so both always match.
 */
class OrderView
{
    public static function time(?Carbon $time): ?string
    {
        return $time?->toIso8601ZuluString('millisecond');
    }

    /** @return array<string, mixed> */
    public static function order(Order $order): array
    {
        $order->loadMissing(['lines', 'kots']);

        return array_filter([
            'id' => $order->public_id,
            'number' => $order->number,
            'type' => $order->type,
            'status' => $order->status,
            'tableId' => $order->table_public_id,
            'guests' => $order->guests,
            'waiterId' => (string) $order->waiter_code,
            'customer' => ['name' => $order->customer_name, 'phone' => $order->customer_phone, 'address' => $order->customer_address],
            'channel' => $order->channel,
            'lines' => $order->lines->map->toCartLine()->map(fn (array $l) => array_filter($l, fn ($v) => $v !== null))->values()->all(),
            'discount' => $order->discount(),
            'serviceCharge' => $order->service_charge,
            'held' => $order->held,
            'kots' => $order->kots->map(fn (Kot $k) => self::kot($k, $order->public_id))->values()->all(),
            'createdAt' => self::time($order->created_at),
            'updatedAt' => self::time($order->updated_at),
            'splitPlan' => $order->split_plan,
            'cancelReason' => $order->cancel_reason,
            'finalBill' => $order->isActive() ? null : $order->final_bill,
            'version' => $order->version,
        ], fn ($v) => $v !== null);
    }

    /** @return array<string, mixed> */
    public static function kot(Kot $kot, string $orderId): array
    {
        return array_filter([
            'id' => $kot->public_id,
            'number' => $kot->number,
            'orderId' => $orderId,
            'createdAt' => self::time($kot->created_at),
            'items' => $kot->items,
            'status' => $kot->status,
            'priority' => $kot->priority,
            'void' => $kot->is_void ?: null,
            'acceptedAt' => self::time($kot->accepted_at),
            'startedAt' => self::time($kot->started_at),
            'readyAt' => self::time($kot->ready_at),
            'servedAt' => self::time($kot->served_at),
        ], fn ($v) => $v !== null);
    }

    /** @return array<string, mixed> */
    public static function payment(Payment $payment, Order $order): array
    {
        return array_filter([
            'id' => $payment->public_id,
            'orderId' => $order->public_id,
            'orderNumber' => $order->number,
            'method' => $payment->method,
            'amount' => $payment->amount,
            'tip' => $payment->tip,
            'tendered' => $payment->tendered,
            'change' => $payment->change_given,
            'reference' => $payment->reference,
            'status' => $payment->status,
            'refundedAmount' => $payment->refunded_amount,
            'createdAt' => self::time($payment->created_at),
            'cashier' => $payment->cashier_name,
        ], fn ($v) => $v !== null);
    }

    /**
     * An order with its payments, as sent in responses and live updates.
     *
     * @return array{order: array<string, mixed>, payments: list<array<string, mixed>>}
     */
    public static function withPayments(Order $order): array
    {
        $order->loadMissing('payments');

        return [
            'order' => self::order($order),
            'payments' => $order->payments->map(fn (Payment $p) => self::payment($p, $order))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function notification(PosNotification $n, ?User $reader = null): array
    {
        return [
            'id' => $n->public_id,
            'type' => $n->type,
            'title' => $n->title,
            'message' => $n->message,
            'createdAt' => self::time($n->created_at),
            'read' => $reader !== null && $n->readers->contains('id', $reader->id),
            'href' => $n->href,
        ];
    }
}
