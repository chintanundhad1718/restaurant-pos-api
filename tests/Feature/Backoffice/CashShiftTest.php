<?php

namespace Tests\Feature\Backoffice;

use App\Enums\StaffRole;

class CashShiftTest extends BackofficeTestCase
{
    public function test_one_shift_per_terminal(): void
    {
        $this->as(StaffRole::Cashier);
        $this->postJson('/api/cash-shifts/start', ['terminal' => 'Counter 1', 'openingCash' => 5000])->assertCreated()
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.openingCash', 5000);
        $this->postJson('/api/cash-shifts/start', ['terminal' => 'Counter 1', 'openingCash' => 100])->assertStatus(409)
            ->assertJsonPath('message', 'A shift is already open on Counter 1.');
        $this->postJson('/api/cash-shifts/start', ['terminal' => 'Counter 2', 'openingCash' => 0])->assertCreated();

        // The sample POS-01 shift (opened at 9 AM by the seeder) plus the two new ones.
        $this->getJson('/api/pos')->assertJsonCount(3, 'data.cashShifts')->assertJsonPath('data.cashShifts.0.terminal', 'POS-01');

        $this->postJson('/api/cash-shifts/end', ['terminal' => 'Counter 1'])->assertOk()->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.startedAt', null);
        $this->postJson('/api/cash-shifts/end', ['terminal' => 'Counter 1'])->assertStatus(409);
        $this->getJson('/api/pos')->assertJsonCount(2, 'data.cashShifts');
    }

    public function test_staff_without_billing_cannot_open_the_drawer(): void
    {
        $this->as(StaffRole::Chef)->postJson('/api/cash-shifts/start', ['terminal' => 'Counter 1', 'openingCash' => 5000])->assertForbidden();
        $this->as(StaffRole::Cashier)->postJson('/api/cash-shifts/start', ['terminal' => 'Counter 1', 'openingCash' => -1])->assertStatus(422);
    }
}
