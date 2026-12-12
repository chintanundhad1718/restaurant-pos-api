<?php

namespace Tests\Feature\Orders;

use App\Enums\StaffRole;
use App\Models\Payment;

/** 2 x Dal Makhani (299) + 5% GST = 627.90, rounded to 628. */
class PaymentTest extends OrderTestCase
{
    public function test_payment_cannot_be_more_than_the_balance_due(): void
    {
        $this->as(StaffRole::Cashier)->sentOrder();
        $this->pay('ord_t1', 700)->assertStatus(422)->assertJsonPath('message', 'Amount cannot be more than the balance due (₹628).');
        $this->pay('ord_t1', 300)->assertCreated()->assertJsonPath('data.payment.amount', 300)->assertJsonPath('data.payment.cashier', Payment::first()->cashier_name);
        $this->pay('ord_t1', 329)->assertStatus(422)->assertJsonPath('message', 'Amount cannot be more than the balance due (₹328).');
        $this->pay('ord_t1', 100, ['tip' => 150])->assertStatus(422)->assertJsonPath('message', 'Tip looks too high. Please check.');
    }

    public function test_cash_change_is_worked_out_by_the_server(): void
    {
        $this->as(StaffRole::Cashier)->sentOrder();
        $this->pay('ord_t1', 628, ['method' => 'cash', 'tendered' => 600, 'tip' => 0])->assertStatus(422)
            ->assertJsonPath('message', 'Cash received must be at least ₹628.');
        $res = $this->pay('ord_t1', 628, ['method' => 'cash', 'tendered' => 700, 'tip' => 20, 'reference' => null])->assertCreated();
        $this->assertEquals(700, $res->json('data.payment.tendered'));
        $this->assertEquals(52, $res->json('data.payment.change'));
    }

    public function test_the_same_attempt_is_recorded_once(): void
    {
        $this->as(StaffRole::Cashier)->sentOrder();
        $this->pay('ord_t1', 200, ['id' => 'pay_same'])->assertCreated();
        $this->pay('ord_t1', 200, ['id' => 'pay_same'])->assertCreated()->assertJsonCount(1, 'data.payments');
        $this->assertSame(1, Payment::count());
    }

    public function test_a_failed_payment_is_recorded_and_announced(): void
    {
        $this->as(StaffRole::Cashier)->sentOrder();
        $this->pay('ord_t1', 628, ['method' => 'upi', 'status' => 'failed', 'reference' => 'UPI · not received'])->assertCreated()
            ->assertJsonPath('data.payment.status', 'failed');
        $this->getJson('/api/notifications')->assertJsonPath('data.0.type', 'payment_failed')
            ->assertJsonPath('data.0.title', 'UPI payment failed')
            ->assertJsonPath('data.0.message', 'Order #1001 · ₹628 not received. Retry or use another method.')
            ->assertJsonPath('data.0.read', false);
        // A failed attempt does not count as paid.
        $this->postJson('/api/orders/ord_t1/complete')->assertStatus(422)->assertJsonPath('message', 'Order #1001 is not fully paid yet.');
    }

    public function test_a_fully_paid_order_is_completed_with_its_bill_saved(): void
    {
        $this->as(StaffRole::Cashier)->sentOrder();
        $this->pay('ord_t1', 328)->assertCreated();
        $this->postJson('/api/orders/ord_t1/complete')->assertStatus(422);
        $this->pay('ord_t1', 300, ['method' => 'upi'])->assertCreated();

        $res = $this->postJson('/api/orders/ord_t1/complete')->assertOk()
            ->assertJsonPath('data.order.status', 'paid')
            ->assertJsonPath('data.order.finalBill.total', 628);
        $this->assertEquals(627.9, $res->json('data.order.finalBill.subtotal') + $res->json('data.order.finalBill.addedTax'));
        $this->postJson('/api/orders/ord_t1/complete')->assertOk(); // sent twice
        $this->pay('ord_t1', 1)->assertStatus(409);

        // The table is free again.
        $this->saveOrder('ord_t2')->assertCreated();
    }

    public function test_refunds_need_the_permission_and_stay_within_the_payment(): void
    {
        $this->as(StaffRole::Cashier)->sentOrder();
        $this->pay('ord_t1', 628, ['id' => 'pay_r'])->assertCreated();
        $this->postJson('/api/orders/ord_t1/complete')->assertOk();
        $this->postJson('/api/payments/pay_r/refund', ['amount' => 100, 'reason' => 'Cold food'])->assertForbidden();

        $this->as(StaffRole::Manager);
        $this->postJson('/api/payments/pay_r/refund', ['amount' => 700, 'reason' => 'Cold food'])->assertStatus(422)
            ->assertJsonPath('message', 'You can refund up to ₹628 on this payment.');
        $this->postJson('/api/payments/pay_r/refund', ['amount' => 128, 'reason' => 'Cold food'])->assertOk()
            ->assertJsonPath('data.payments.0.status', 'partially_refunded')
            ->assertJsonPath('data.payments.0.refundedAmount', 128)
            ->assertJsonPath('data.payments.0.reference', 'VISA 4417 · Refund: Cold food');
        $this->postJson('/api/payments/pay_r/refund', ['amount' => 500, 'reason' => 'Rest'])->assertOk()
            ->assertJsonPath('data.payments.0.status', 'refunded');
        $this->postJson('/api/payments/pay_r/refund', ['amount' => 1, 'reason' => 'Again'])->assertStatus(422);
    }

    public function test_cancel_needs_the_permission_and_no_money_taken(): void
    {
        $this->as(StaffRole::Cashier)->sentOrder();
        $this->postJson('/api/orders/ord_t1/cancel', ['reason' => 'Guest left'])->assertForbidden();
        $this->pay('ord_t1', 100, ['id' => 'pay_c'])->assertCreated();

        $this->as(StaffRole::Manager);
        $this->postJson('/api/orders/ord_t1/cancel', ['reason' => 'Guest left'])->assertStatus(422)
            ->assertJsonPath('message', 'Order #1001 has payments. Refund them first, then cancel the order.');
        $this->postJson('/api/payments/pay_c/refund', ['amount' => 100, 'reason' => 'Guest left'])->assertOk();
        $this->postJson('/api/orders/ord_t1/cancel', ['reason' => '  '])->assertStatus(422);
        $this->postJson('/api/orders/ord_t1/cancel', ['reason' => 'Guest left'])->assertOk()
            ->assertJsonPath('data.order.status', 'cancelled')
            ->assertJsonPath('data.order.cancelReason', 'Guest left')
            ->assertJsonPath('data.order.finalBill.total', 628);
    }
}
