<?php

namespace Tests\Feature\Backoffice;

use App\Enums\StaffRole;
use App\Support\Billing;
use Database\Seeders\PastOrderSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ReportTest extends BackofficeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PastOrderSeeder::class);
    }

    public function test_past_days_add_up_to_the_saved_bills_and_payments(): void
    {
        // An order paid today must not be in the past days.
        $this->as(StaffRole::Cashier)->sentOrder();
        $this->pay('ord_t1', 628)->assertCreated();
        $this->postJson('/api/orders/ord_t1/complete')->assertOk();

        $res = $this->as(StaffRole::Manager)->getJson('/api/reports?days=7')->assertOk()->assertJsonCount(7, 'data.days');
        $today = Carbon::now(config('pos.timezone'))->startOfDay();
        $this->assertSame($today->copy()->subDay()->toDateString(), $res->json('data.to'));

        $orders = DB::table('orders')->where('status', 'paid')
            ->whereBetween('business_date', [$today->copy()->subDays(7)->toDateString(), $today->copy()->subDay()->toDateString()])->get();
        $billed = Billing::round2($orders->sum(fn ($o) => json_decode($o->final_bill, true)['total']));
        $this->assertGreaterThan(200, $orders->count());
        $this->assertEquals($billed, $res->json('data.totals.billed'));
        $this->assertEquals($billed, Billing::round2(collect($res->json('data.days'))->sum('sales')));
        $this->assertSame($orders->count(), $res->json('data.totals.orders'));

        $payments = DB::table('payments')->whereIn('order_id', DB::table('orders')
            ->whereBetween('business_date', [$today->copy()->subDays(7)->toDateString(), $today->copy()->subDay()->toDateString()])->pluck('id'))->get();
        $recon = collect($res->json('data.recon'));
        $this->assertEquals(Billing::round2($payments->where('status', '!=', 'failed')->sum('amount')), Billing::round2($recon->sum('received')));
        $this->assertSame($payments->where('status', 'failed')->count(), $recon->sum('failed'));

        $taxes = collect($res->json('data.taxRows'));
        $this->assertEqualsWithDelta($res->json('data.totals.addedTax') + $res->json('data.totals.includedTax'), $taxes->sum('cgst') + $taxes->sum('sgst'), 0.05);
        $this->assertEquals(collect($res->json('data.days'))->sum('orders'), $res->json('data.totals.orders'));
    }

    public function test_yesterday_by_hour_matches_the_payments(): void
    {
        $res = $this->as(StaffRole::Waiter)->getJson('/api/reports/yesterday')->assertOk();
        $day = Carbon::now(config('pos.timezone'))->subDay()->toDateString();
        $ids = DB::table('orders')->where('business_date', $day)->pluck('id');
        $sales = DB::table('payments')->whereIn('order_id', $ids)->whereIn('status', ['paid', 'partially_refunded', 'refunded'])->sum('amount');

        $this->assertSame($day, $res->json('data.date'));
        $this->assertEquals(Billing::round2((float) $sales), Billing::round2(collect($res->json('data.hours'))->sum('sales')));
        $this->assertSame(DB::table('orders')->where('business_date', $day)->where('status', '!=', 'cancelled')->count(), collect($res->json('data.hours'))->sum('orders'));
    }

    public function test_reports_need_the_reports_permission(): void
    {
        $this->as(StaffRole::Cashier)->getJson('/api/reports?days=7')->assertForbidden();
        $this->as(StaffRole::Manager)->getJson('/api/reports?days=500')->assertStatus(422);
    }
}
