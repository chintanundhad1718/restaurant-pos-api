<?php

namespace Tests\Feature\Orders;

use App\Enums\StaffRole;
use App\Events\NotificationCreated;
use App\Events\OrderChanged;
use App\Events\OrderRemoved;
use App\Models\Branch;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Facades\Event;

class LiveUpdateTest extends OrderTestCase
{
    public function test_changes_are_sent_to_the_branch_channel(): void
    {
        Event::fake([OrderChanged::class, OrderRemoved::class, NotificationCreated::class]);

        $this->as(StaffRole::Waiter)->sentOrder('ord_t1', ['lines' => [$this->line('ln_a', 'bv_masala_chai', 1)]]);
        Event::assertDispatchedTimes(OrderChanged::class, 2);
        Event::assertDispatched(OrderChanged::class, function (OrderChanged $e) {
            return $e->broadcastOn()->name === 'private-branch.br_kor'
                && $e->broadcastAs() === 'order.changed'
                && $e->broadcastWith()['order']['id'] === 'ord_t1'
                && $e->broadcastWith()['order']['version'] === 2
                && count($e->broadcastWith()['order']['kots']) === 1;
        });

        $this->saveOrder('ord_t2', ['tableId' => 'T6', 'lines' => []])->assertCreated();
        $this->deleteJson('/api/orders/ord_t2')->assertNoContent();
        Event::assertDispatched(OrderRemoved::class, fn (OrderRemoved $e) => $e->broadcastWith() === ['id' => 'ord_t2']);
    }

    public function test_a_change_still_saves_when_the_websocket_server_is_down(): void
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.options.port' => 1, 'broadcasting.connections.reverb.options.host' => '127.0.0.1']);
        $this->as(StaffRole::Waiter)->saveOrder()->assertCreated();
    }

    public function test_staff_may_only_listen_to_their_own_branch(): void
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key', 'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => '1']);
        $other = Branch::where('public_id', '!=', 'br_kor')->firstOrFail();
        // Channels were registered on the "null" broadcaster at boot: register them on Reverb.
        app(BroadcastManager::class)->forgetDrivers();
        require base_path('routes/channels.php');

        $this->as(StaffRole::Waiter);
        $this->postJson('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-branch.br_kor'])
            ->assertOk()->assertJsonStructure(['auth']);
        $this->postJson('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-branch.'.$other->public_id])->assertForbidden();

        $this->as(StaffRole::Owner);
        $this->postJson('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-branch.'.$other->public_id])->assertOk();
    }
}
