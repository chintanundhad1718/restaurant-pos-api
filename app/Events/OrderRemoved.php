<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/** An empty order that was never sent to the kitchen was removed. */
class OrderRemoved implements ShouldBroadcastNow
{
    public function __construct(public string $branchPublicId, public string $orderId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('branch.'.$this->branchPublicId);
    }

    public function broadcastAs(): string
    {
        return 'order.removed';
    }

    public function broadcastWith(): array
    {
        return ['id' => $this->orderId];
    }
}
