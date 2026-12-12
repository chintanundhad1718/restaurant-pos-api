<?php

namespace Tests\Feature\Orders;

use App\Enums\StaffRole;

class MergeTest extends OrderTestCase
{
    public function test_merge_moves_items_and_tickets_into_the_target(): void
    {
        $this->as(StaffRole::Waiter);
        $this->sentOrder('ord_a', ['tableId' => 'T2', 'guests' => 2, 'lines' => [$this->line('ln_1', 'bv_masala_chai', 2)]]);
        $this->sentOrder('ord_b', ['tableId' => 'T4', 'guests' => 3, 'lines' => [$this->line('ln_2', 'bv_masala_chai', 1), $this->line('ln_3', 'ds_kulfi', 1)]]);

        $res = $this->postJson('/api/orders/ord_a/merge', ['sourceId' => 'ord_b'])->assertOk();
        $res->assertJsonPath('data.target.order.guests', 5)
            ->assertJsonCount(2, 'data.target.order.lines')
            ->assertJsonPath('data.target.order.lines.0.qty', 3)
            ->assertJsonPath('data.target.order.lines.0.sentQty', 3)
            ->assertJsonCount(2, 'data.target.order.kots')
            ->assertJsonPath('data.target.order.kots.1.orderId', 'ord_a')
            ->assertJsonPath('data.source.order.status', 'cancelled')
            ->assertJsonPath('data.source.order.cancelReason', 'Merged into order #1001')
            ->assertJsonCount(0, 'data.source.order.lines')
            ->assertJsonPath('data.source.order.finalBill.total', 0);

        // T4 is free again.
        $this->saveOrder('ord_c', ['tableId' => 'T4'])->assertCreated();
    }

    public function test_orders_with_a_discount_or_payment_are_not_merged(): void
    {
        $this->as(StaffRole::Cashier);
        $this->sentOrder('ord_a', ['tableId' => 'T2']);
        $this->sentOrder('ord_b', ['tableId' => 'T4', 'discount' => ['kind' => 'percent', 'value' => 5, 'reason' => '']]);
        $this->postJson('/api/orders/ord_a/merge', ['sourceId' => 'ord_b'])->assertStatus(422)
            ->assertJsonPath('message', 'Order #1002 has a discount, so it cannot be merged.');
        $this->postJson('/api/orders/ord_a/merge', ['sourceId' => 'ord_a'])->assertStatus(422);
        $this->postJson('/api/orders/ord_a/merge', ['sourceId' => 'ord_zz'])->assertNotFound();
    }
}
