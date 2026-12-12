<?php

namespace App\Events;

use App\Models\Order;
use App\Support\OrderView;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/** An order, its KOTs or its payments changed. Sends the whole order and its payments. */
class OrderChanged implements ShouldBroadcastNow
{
    /** @var array{order: array<string, mixed>, payments: list<array<string, mixed>>} */
    public array $data;

    public function __construct(public Order $order)
    {
        $this->data = OrderView::withPayments($order);
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('branch.'.$this->order->branch->public_id);
    }

    public function broadcastAs(): string
    {
        return 'order.changed';
    }

    public function broadcastWith(): array
    {
        return $this->data;
    }
}
