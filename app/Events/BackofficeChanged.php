<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Tells the terminals of a branch that back office data changed, so open
 * screens load it again. Area is one of: inventory, customers, staff, roles.
 */
class BackofficeChanged implements ShouldBroadcastNow
{
    public function __construct(public string $branchPublicId, public string $area) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('branch.'.$this->branchPublicId);
    }

    public function broadcastAs(): string
    {
        return 'backoffice.changed';
    }

    public function broadcastWith(): array
    {
        return ['area' => $this->area];
    }
}
