<?php

namespace App\Events;

use App\Models\PosNotification;
use App\Support\OrderView;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class NotificationCreated implements ShouldBroadcastNow
{
    public function __construct(public PosNotification $notification, public string $branchPublicId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('branch.'.$this->branchPublicId);
    }

    public function broadcastAs(): string
    {
        return 'notification.created';
    }

    public function broadcastWith(): array
    {
        return ['notification' => OrderView::notification($this->notification)];
    }
}
