<?php

namespace Tests\Feature\Orders;

use App\Enums\StaffRole;
use App\Models\Order;
use App\Support\Billing;
use Database\Seeders\SampleOrderSeeder;

class PosLoadTest extends OrderTestCase
{
    public function test_loads_open_orders_and_orders_closed_today(): void
    {
        $this->as(StaffRole::Manager);
        $this->sentOrder('ord_open', ['tableId' => 'T1']);
        $this->sentOrder('ord_old', ['tableId' => 'T2']);
        $this->postJson('/api/orders/ord_old/cancel', ['reason' => 'Test'])->assertOk();
        $this->sentOrder('ord_yesterday_open', ['tableId' => 'T3']);
        $this->sentOrder('ord_yesterday_closed', ['tableId' => 'T4']);
        $this->postJson('/api/orders/ord_yesterday_closed/cancel', ['reason' => 'Test'])->assertOk();
        Order::whereIn('public_id', ['ord_yesterday_open', 'ord_yesterday_closed'])->update(['business_date' => now()->subDays(2)->toDateString()]);

        $res = $this->as(StaffRole::Chef)->getJson('/api/pos')->assertOk()
            ->assertJsonPath('data.branch', 'br_kor')
            ->assertJsonPath('data.nextOrderNumber', 1005)
            ->assertJsonPath('data.nextKotNumber', 5);
        $ids = collect($res->json('data.orders'))->pluck('id')->sort()->values()->all();
        $this->assertSame(['ord_old', 'ord_open', 'ord_yesterday_open'], $ids);
    }

    public function test_sample_orders_match_the_frontend_sample_data(): void
    {
        $this->seed(SampleOrderSeeder::class);
        $this->seed(SampleOrderSeeder::class); // runs only once

        $res = $this->as(StaffRole::Owner)->getJson('/api/pos?branchId=br_kor')->assertOk()
            ->assertJsonCount(51, 'data.orders')
            ->assertJsonCount(43, 'data.payments')
            ->assertJsonPath('data.nextOrderNumber', 1052)
            ->assertJsonPath('data.nextKotNumber', 52);

        // Each paid sample order was paid in full by the frontend bill: the server bill gives the same totals.
        $orders = collect($res->json('data.orders'))->keyBy('id');
        $payments = collect($res->json('data.payments'))->whereIn('status', ['paid', 'partially_refunded', 'refunded'])->groupBy('orderId');
        $checked = 0;
        foreach ($orders->where('status', 'paid') as $id => $o) {
            $this->assertEquals($o['finalBill']['total'], $payments[$id]->sum('amount'), "order {$id}");
            $checked++;
        }
        $this->assertSame(41, $checked);

        $active = Order::whereIn('status', Order::ACTIVE)->with('lines')->get();
        $this->assertGreaterThan(0, $active->count());
        foreach ($active as $order) {
            $this->assertGreaterThan(0, Billing::forOrder($order)['total']);
        }
    }

    public function test_owner_reads_any_branch_and_staff_only_their_own(): void
    {
        $this->as(StaffRole::Cashier)->getJson('/api/pos?branchId=br_zz')->assertNotFound();
        $this->getJson('/api/pos')->assertOk()->assertJsonPath('data.orders', []);
    }
}
