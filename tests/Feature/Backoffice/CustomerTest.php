<?php

namespace Tests\Feature\Backoffice;

use App\Enums\StaffRole;
use App\Models\Customer;

class CustomerTest extends BackofficeTestCase
{
    private function customer(array $overrides = []): array
    {
        return array_merge(['name' => 'Tara Shah', 'phone' => '98861 00000', 'email' => '', 'notes' => '', 'tags' => ['Regular'],
            // Sent by the screen but kept by the server.
            'loyaltyPoints' => 999, 'pastVisits' => 50], $overrides);
    }

    public function test_customers_are_saved_with_server_kept_points(): void
    {
        $this->as(StaffRole::Waiter)->putJson('/api/customers/cus_t', $this->customer())->assertCreated();
        $c = Customer::where('public_id', 'cus_t')->first();
        $this->assertSame(0, $c->loyalty_points);
        $this->assertSame(0, $c->past_visits);
        $this->assertSame('9886100000', $c->phone_key);

        // Same number written another way is still the same customer.
        $this->putJson('/api/customers/cus_u', $this->customer(['phone' => '+91 98861-00000']))->assertStatus(422)
            ->assertJsonPath('errors.phone.0', 'Another customer has this number.');
        $this->putJson('/api/customers/cus_u', $this->customer(['phone' => '12345']))->assertStatus(422)
            ->assertJsonPath('errors.phone.0', 'Enter a valid 10-digit mobile number.');
        $this->putJson('/api/customers/cus_t', $this->customer(['notes' => 'Window seat']))->assertOk();
        $this->deleteJson('/api/customers/cus_t')->assertOk()->assertJsonCount(8, 'data.customers');
    }

    public function test_points_are_added_and_redeemed_once_and_never_below_zero(): void
    {
        $this->as(StaffRole::Cashier);
        $points = fn (int $n, string $id) => $this->postJson('/api/customers/cus_5/points', ['id' => $id, 'points' => $n, 'reason' => 'Birthday']);

        $points(-50, 'ly_t1')->assertStatus(422)->assertJsonPath('message', 'Only 21 points available.');
        $points(30, 'ly_t2')->assertOk();
        $points(30, 'ly_t2')->assertOk();
        $points(-51, 'ly_t3')->assertOk();
        $this->assertSame(0, Customer::where('public_id', 'cus_5')->value('loyalty_points'));
        $this->assertDatabaseCount('loyalty_entries', 6);
    }

    public function test_points_need_the_discount_permission(): void
    {
        $this->as(StaffRole::Waiter)->postJson('/api/customers/cus_5/points', ['id' => 'ly_w', 'points' => 10, 'reason' => 'Birthday'])->assertForbidden();
        $this->as(StaffRole::Chef)->putJson('/api/customers/cus_t', $this->customer())->assertForbidden();
    }
}
