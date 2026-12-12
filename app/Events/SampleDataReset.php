<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * The owner put all data back to the sample data. Every open screen of the
 * branch reloads, because almost everything it shows has changed.
 */
class SampleDataReset implements ShouldBroadcastNow
{
    public function __construct(public string $branchPublicId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('branch.'.$this->branchPublicId);
    }

    public function broadcastAs(): string
    {
        return 'sample-data.reset';
    }

    public function broadcastWith(): array
    {
        return [];
    }
}
