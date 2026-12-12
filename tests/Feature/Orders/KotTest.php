<?php

namespace Tests\Feature\Orders;

use App\Enums\StaffRole;
use App\Models\Kot;
use App\Models\RolePermission;

class KotTest extends OrderTestCase
{
    private function lines(): array
    {
        return ['lines' => [$this->line('ln_a', 'mn_dal_makhani', 2, 'full'), $this->line('ln_b', 'bv_masala_chai', 1)]];
    }

    public function test_sending_to_the_kitchen_makes_a_numbered_ticket_once(): void
    {
        $this->as(StaffRole::Waiter)->saveOrder('ord_t1', $this->lines())->assertCreated();
        $res = $this->postJson('/api/orders/ord_t1/kots', ['id' => 'kot_a'])->assertOk();

        $res->assertJsonPath('data.order.kots.0.id', 'kot_a')
            ->assertJsonPath('data.order.kots.0.number', 1)
            ->assertJsonPath('data.order.kots.0.status', 'new')
            ->assertJsonPath('data.order.kots.0.items.0.station', 'kitchen')
            ->assertJsonPath('data.order.kots.0.items.0.variant', 'Full')
            ->assertJsonPath('data.order.kots.0.items.1.station', 'bar')
            ->assertJsonPath('data.order.lines.0.sentQty', 2)
            ->assertJsonPath('data.order.lines.1.sentQty', 1);

        // The same request again (a retry) does not make a second ticket.
        $this->postJson('/api/orders/ord_t1/kots', ['id' => 'kot_a'])->assertOk()->assertJsonCount(1, 'data.order.kots');
        $this->postJson('/api/orders/ord_t1/kots', ['id' => 'kot_b'])->assertStatus(422)->assertJsonPath('message', 'Nothing new to send to the kitchen.');

        // Only the new units go on the next ticket.
        $this->saveOrder('ord_t1', ['lines' => [$this->line('ln_a', 'mn_dal_makhani', 3, 'full'), $this->line('ln_b', 'bv_masala_chai', 1)]])->assertOk();
        $this->postJson('/api/orders/ord_t1/kots', ['id' => 'kot_b'])->assertOk()
            ->assertJsonPath('data.order.kots.1.number', 2)
            ->assertJsonCount(1, 'data.order.kots.1.items')
            ->assertJsonPath('data.order.kots.1.items.0.qty', 1);
    }

    public function test_tickets_move_one_step_at_a_time(): void
    {
        $this->as(StaffRole::Waiter)->sentOrder('ord_t1', $this->lines());
        $this->as(StaffRole::Chef);
        $move = fn (string $to) => $this->patchJson('/api/kots/kot_ord_t1_1', ['action' => 'status', 'status' => $to]);

        $move('preparing')->assertStatus(422)->assertJsonPath('message', 'Ticket 1 cannot move to preparing now. Reload and try again.');
        $move('accepted')->assertOk()->assertJsonPath('data.order.kots.0.status', 'accepted');
        $move('accepted')->assertOk(); // sent twice
        $move('preparing')->assertOk();
        $res = $move('ready')->assertOk()->assertJsonPath('data.order.kots.0.items.0.done', true)->assertJsonPath('data.order.kots.0.items.1.done', true);
        $readyAt = $res->json('data.order.kots.0.readyAt');
        $this->assertNotNull($readyAt);

        // The floor hears about it.
        $this->getJson('/api/notifications')->assertJsonPath('data.0.type', 'order_ready')
            ->assertJsonPath('data.0.title', 'Order #1001 is ready')
            ->assertJsonPath('data.0.message', 'Table T5 · ready for pickup at the pass');

        $move('served')->assertOk()->assertJsonPath('data.order.kots.0.status', 'served');
        // Recall keeps the first ready time.
        $move('ready')->assertOk()->assertJsonMissingPath('data.order.kots.0.servedAt')->assertJsonPath('data.order.kots.0.readyAt', $readyAt);
        $move('preparing')->assertOk()->assertJsonMissingPath('data.order.kots.0.readyAt')->assertJsonPath('data.order.kots.0.items.0.done', false);
        $move('new')->assertStatus(422);
    }

    public function test_items_priority_and_stations(): void
    {
        $this->as(StaffRole::Waiter)->sentOrder('ord_t1', $this->lines());
        $this->as(StaffRole::Chef);

        $this->patchJson('/api/kots/kot_ord_t1_1', ['action' => 'item', 'index' => 0, 'done' => true])->assertOk()->assertJsonPath('data.order.kots.0.items.0.done', true);
        $this->patchJson('/api/kots/kot_ord_t1_1', ['action' => 'item', 'index' => 9, 'done' => true])->assertStatus(422);
        $this->patchJson('/api/kots/kot_ord_t1_1', ['action' => 'priority', 'priority' => true])->assertOk()->assertJsonPath('data.order.kots.0.priority', true);

        $this->patchJson('/api/kots/kot_ord_t1_1', ['action' => 'item', 'index' => 0, 'done' => false])->assertOk();
        $this->patchJson('/api/kots/kot_ord_t1_1', ['action' => 'station', 'station' => 'bar'])->assertOk()
            ->assertJsonPath('data.order.kots.0.status', 'new')
            ->assertJsonPath('data.order.kots.0.items.1.done', true);
        $this->patchJson('/api/kots/kot_ord_t1_1', ['action' => 'station', 'station' => 'kitchen'])->assertOk()
            ->assertJsonPath('data.order.kots.0.status', 'ready');
        $this->assertNotNull(Kot::first()->ready_at);
    }

    public function test_a_void_ticket_can_be_closed_from_any_step(): void
    {
        $this->as(StaffRole::Manager)->sentOrder('ord_t1', $this->lines());
        $this->saveOrder('ord_t1', ['lines' => [$this->line('ln_a', 'mn_dal_makhani', 2, 'full')], 'voidKotId' => 'kot_v'])->assertOk();
        $this->patchJson('/api/kots/kot_v', ['action' => 'status', 'status' => 'served'])->assertOk()
            ->assertJsonPath('data.order.kots.1.status', 'served');
    }

    public function test_only_kitchen_staff_use_the_kitchen_display(): void
    {
        $this->as(StaffRole::Waiter)->sentOrder('ord_t1', $this->lines());
        $this->as(StaffRole::Manager);
        RolePermission::where('role', 'manager')->where('permission', 'kitchen.view')->delete();
        $this->patchJson('/api/kots/kot_ord_t1_1', ['action' => 'status', 'status' => 'accepted'])->assertForbidden();
        $this->patchJson('/api/kots/kot_missing', ['action' => 'status', 'status' => 'accepted'])->assertForbidden();
    }
}
