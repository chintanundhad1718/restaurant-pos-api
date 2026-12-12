<?php

namespace Tests\Feature\Orders;

use App\Enums\StaffRole;
use App\Models\Branch;
use App\Models\MenuItemVariant;
use App\Models\Order;

class OrderSaveTest extends OrderTestCase
{
    public function test_waiter_creates_a_dine_in_order_priced_from_the_menu(): void
    {
        $res = $this->as(StaffRole::Waiter)->saveOrder('ord_t1', [
            'lines' => [
                $this->line('ln_a', 'mn_dal_makhani', 2, 'full'),
                // Medium pizza (449) + cheese burst (99) + extra cheese (60), add-ons sent in a different order.
                $this->line('ln_b', 'pz_margherita', 1, 'med', [['pz_top', 'cheese'], ['pz_crust', 'stuffed']], ' no onion '),
            ],
        ]);

        $res->assertCreated()
            ->assertJsonPath('data.order.id', 'ord_t1')
            ->assertJsonPath('data.order.number', 1001)
            ->assertJsonPath('data.order.tableId', 'T5')
            ->assertJsonPath('data.order.version', 1)
            ->assertJsonPath('data.order.lines.0.sentQty', 0)
            ->assertJsonPath('data.order.lines.1.addons.0.optionId', 'stuffed')
            ->assertJsonPath('data.order.lines.1.addons.1.optionId', 'cheese')
            ->assertJsonPath('data.order.lines.1.variant.name', 'Medium 10"')
            ->assertJsonPath('data.order.lines.1.note', 'no onion')
            ->assertJsonPath('data.order.lines.1.taxClassId', 'gst_5')
            ->assertJsonPath('data.payments', []);
        $this->assertEquals(299, $res->json('data.order.lines.0.unitPrice'));
        $this->assertEquals(608, $res->json('data.order.lines.1.unitPrice'));

        // Second order gets the next number.
        $this->saveOrder('ord_t2', ['tableId' => 'T6'])->assertCreated()->assertJsonPath('data.order.number', 1002);
    }

    public function test_saving_again_keeps_the_price_the_line_was_added_at(): void
    {
        $this->as(StaffRole::Owner)->saveOrder()->assertCreated();
        MenuItemVariant::where('public_id', 'full')->update(['price' => 999]);

        $res = $this->saveOrder('ord_t1', ['lines' => [$this->line('ln_a', 'mn_dal_makhani', 3, 'full')]])->assertOk();
        $this->assertEquals(299, $res->json('data.order.lines.0.unitPrice'));
        $res->assertJsonPath('data.order.lines.0.qty', 3)->assertJsonPath('data.order.version', 2);
    }

    public function test_a_table_can_have_only_one_open_order(): void
    {
        $this->as(StaffRole::Waiter)->saveOrder('ord_t1')->assertCreated();
        $this->saveOrder('ord_t2')->assertStatus(409)->assertJsonPath('message', 'Table T5 already has an open order (#1001). Reload and try again.');

        // Moving the first order frees T5.
        $this->saveOrder('ord_t1', ['tableId' => 'T6'])->assertOk()->assertJsonPath('data.order.tableId', 'T6');
        $this->saveOrder('ord_t2')->assertCreated();
        $this->saveOrder('ord_t2', ['tableId' => 'T6'])->assertStatus(409);
        $this->saveOrder('ord_t3', ['tableId' => 'T99'])->assertStatus(422);
        $this->saveOrder('ord_t4', ['tableId' => null])->assertStatus(422)->assertJsonPath('message', 'Pick a table for a dine-in order.');
    }

    public function test_menu_rules_are_checked_for_new_lines(): void
    {
        $this->as(StaffRole::Waiter);
        $this->saveOrder('ord_t1', ['lines' => [$this->line('ln_a', 'st_fish_amritsari')]])
            ->assertStatus(422)->assertJsonPath('message', 'Amritsari Fish is sold out.');
        $this->saveOrder('ord_t1', ['lines' => [$this->line('ln_a', 'zz_unknown')]])->assertStatus(422);
        $this->saveOrder('ord_t1', ['lines' => [$this->line('ln_a', 'pz_margherita', 1, 'med')]])
            ->assertStatus(422)->assertJsonPath('message', 'Pick Crust for Margherita again.');
        $this->saveOrder('ord_t1', ['lines' => [$this->line('ln_a', 'pz_margherita', 1, 'xxl', [['pz_crust', 'thin']])]])->assertStatus(422);
        $this->saveOrder('ord_t1', ['lines' => [$this->line('ln_a', 'bv_masala_chai', 1, null, [['spice', 'hot']])]])->assertStatus(422);
        $this->saveOrder('ord_t1', ['lines' => [$this->line('ln_a', 'bv_masala_chai'), $this->line('ln_a', 'bv_coke')]])->assertStatus(422);
        $this->assertSame(0, Order::count());
    }

    public function test_voiding_sent_items_needs_the_cancel_permission_and_makes_a_void_ticket(): void
    {
        $this->as(StaffRole::Waiter)->sentOrder('ord_t1', ['lines' => [
            $this->line('ln_a', 'mn_dal_makhani', 2, 'full'),
            $this->line('ln_b', 'bv_masala_chai', 2),
        ]]);

        $this->saveOrder('ord_t1', ['lines' => [$this->line('ln_a', 'mn_dal_makhani', 1, 'full'), $this->line('ln_b', 'bv_masala_chai', 2)]])
            ->assertForbidden();

        $res = $this->as(StaffRole::Manager)->saveOrder('ord_t1', [
            'lines' => [$this->line('ln_a', 'mn_dal_makhani', 1, 'full')],
            'voidKotId' => 'kot_void_1',
        ])->assertOk();

        $res->assertJsonPath('data.order.lines.0.qty', 1)
            ->assertJsonPath('data.order.lines.0.sentQty', 1)
            ->assertJsonCount(2, 'data.order.kots')
            ->assertJsonPath('data.order.kots.1.id', 'kot_void_1')
            ->assertJsonPath('data.order.kots.1.number', 2)
            ->assertJsonPath('data.order.kots.1.void', true)
            ->assertJsonPath('data.order.kots.1.priority', true)
            ->assertJsonPath('data.order.kots.1.items.0.qty', 1)
            ->assertJsonPath('data.order.kots.1.items.1.itemId', 'bv_masala_chai')
            ->assertJsonPath('data.order.kots.1.items.1.qty', 2)
            ->assertJsonPath('data.order.kots.1.items.1.station', 'bar');

        // Changing the choices of a sent line is refused.
        $this->saveOrder('ord_t1', ['lines' => [$this->line('ln_a', 'mn_dal_makhani', 1, 'half')]])
            ->assertStatus(422)->assertJsonPath('message', 'Dal Makhani was already sent to the kitchen and cannot be changed. Void it instead.');
    }

    public function test_discounts_need_the_permission_and_stay_within_the_limit(): void
    {
        $this->as(StaffRole::Waiter)->saveOrder()->assertCreated();
        $this->saveOrder('ord_t1', ['discount' => ['kind' => 'percent', 'value' => 10, 'reason' => 'Regular']])->assertForbidden();

        $this->as(StaffRole::Cashier);
        $this->saveOrder('ord_t1', ['discount' => ['kind' => 'percent', 'value' => 60, 'reason' => '']])
            ->assertStatus(422)->assertJsonPath('message', 'Discounts can be up to 50% of the bill.');
        $this->saveOrder('ord_t1', ['discount' => ['kind' => 'flat', 'value' => 400, 'reason' => '']])->assertStatus(422);
        $this->saveOrder('ord_t1', ['discount' => ['kind' => 'percent', 'value' => 10, 'reason' => 'Regular']])
            ->assertOk()->assertJsonPath('data.order.discount.reason', 'Regular');

        // The same discount saved again by a waiter is fine, and anybody may remove it.
        $this->as(StaffRole::Waiter);
        $this->saveOrder('ord_t1', ['discount' => ['kind' => 'percent', 'value' => 10, 'reason' => 'Regular'], 'guests' => 3])->assertOk();
        $this->saveOrder('ord_t1', ['discount' => null])->assertOk()->assertJsonMissingPath('data.order.discount');
    }

    public function test_the_bill_cannot_go_below_the_amount_paid(): void
    {
        $this->as(StaffRole::Cashier)->sentOrder();
        $this->pay('ord_t1', 400)->assertCreated();

        // 2 x 299 + 5% = 628. One plate (314) would be below the 400 paid.
        $this->as(StaffRole::Manager)->saveOrder('ord_t1', ['lines' => [$this->line('ln_a', 'mn_dal_makhani', 1, 'full')]])
            ->assertStatus(422)->assertJsonPath('message', 'The bill cannot go below the amount paid. Refund the payment first, then change the bill.');
    }

    public function test_a_split_plan_is_dropped_when_the_total_changes(): void
    {
        $this->as(StaffRole::Cashier)->saveOrder('ord_t1', ['splitPlan' => [314, 314]])->assertCreated()->assertJsonPath('data.order.splitPlan', [314, 314]);
        $this->saveOrder('ord_t1', ['splitPlan' => [314, 314], 'guests' => 4])->assertOk()->assertJsonPath('data.order.splitPlan', [314, 314]);
        $this->saveOrder('ord_t1', ['splitPlan' => [314, 314], 'lines' => [$this->line('ln_a', 'mn_dal_makhani', 3, 'full')]])
            ->assertOk()->assertJsonMissingPath('data.order.splitPlan');
    }

    public function test_staff_can_only_work_with_orders_of_their_own_branch(): void
    {
        $this->as(StaffRole::Waiter)->saveOrder()->assertCreated();
        $other = Branch::where('public_id', '!=', 'br_kor')->firstOrFail();

        $this->as(StaffRole::Waiter, $other);
        $this->saveOrder('ord_t1', ['guests' => 5])->assertForbidden();
        $this->postJson('/api/orders/ord_t1/kots', ['id' => 'kot_x'])->assertForbidden();
        $this->saveOrder('ord_t2', ['branchId' => 'br_kor'])->assertForbidden();
        $this->getJson('/api/pos?branchId=br_kor')->assertForbidden();

        // The owner may work in any branch.
        $this->as(StaffRole::Owner)->saveOrder('ord_t3', ['branchId' => $other->public_id, 'tableId' => 'T1'])
            ->assertCreated()->assertJsonPath('data.order.number', 1001);
        $this->assertSame($other->id, Order::where('public_id', 'ord_t3')->value('branch_id'));
    }

    public function test_chef_cannot_take_orders(): void
    {
        $this->as(StaffRole::Chef)->saveOrder()->assertForbidden();
    }

    public function test_a_closed_order_cannot_be_changed(): void
    {
        $this->as(StaffRole::Manager)->saveOrder()->assertCreated();
        $this->postJson('/api/orders/ord_t1/cancel', ['reason' => 'Guest left'])->assertOk();
        $this->saveOrder('ord_t1')->assertStatus(409)->assertJsonPath('message', 'Order #1001 is already closed. Reload to see it.');
    }

    public function test_only_empty_unsent_orders_can_be_removed(): void
    {
        $this->as(StaffRole::Waiter)->saveOrder('ord_t1', ['lines' => []])->assertCreated();
        $this->deleteJson('/api/orders/ord_t1')->assertNoContent();
        $this->deleteJson('/api/orders/ord_t1')->assertNoContent(); // already gone
        $this->assertSame(0, Order::count());

        $this->sentOrder('ord_t2');
        $this->deleteJson('/api/orders/ord_t2')->assertStatus(409);
    }

    public function test_takeaway_and_delivery_orders(): void
    {
        $this->as(StaffRole::Cashier);
        $this->saveOrder('ord_t1', ['type' => 'takeaway', 'tableId' => 'T5', 'serviceCharge' => true])
            ->assertCreated()->assertJsonMissingPath('data.order.tableId')->assertJsonPath('data.order.serviceCharge', false);

        $this->saveOrder('ord_t2', [
            'type' => 'delivery', 'tableId' => null, 'channel' => 'swiggy',
            'customer' => ['name' => 'Neha', 'phone' => '98450 00000', 'address' => 'HSR Layout'],
        ])->assertCreated()->assertJsonPath('data.order.channel', 'swiggy')->assertJsonPath('data.order.customer.name', 'Neha');

        // A new delivery order is announced to every terminal.
        $this->getJson('/api/notifications')->assertOk()
            ->assertJsonPath('data.0.type', 'new_order')
            ->assertJsonPath('data.0.title', 'New delivery order #1002');
    }

    public function test_a_table_with_an_open_order_cannot_be_deleted(): void
    {
        $this->as(StaffRole::Owner)->saveOrder()->assertCreated();
        $this->deleteJson('/api/branches/br_kor/tables/T5')->assertStatus(409)
            ->assertJsonPath('message', 'Table T5 has an open order (#1001). Close or move it first.');
    }
}
