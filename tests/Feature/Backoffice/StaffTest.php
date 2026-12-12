<?php

namespace Tests\Feature\Backoffice;

use App\Enums\StaffRole;
use App\Models\Attendance;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class StaffTest extends BackofficeTestCase
{
    private function employee(array $overrides = []): array
    {
        return array_merge(['name' => 'Ravi Teja', 'role' => 'waiter', 'phone' => '98450 00299', 'email' => 'ravi@saffrontable.example', 'active' => true], $overrides);
    }

    public function test_a_manager_adds_an_employee_without_login_details(): void
    {
        $this->as(StaffRole::Manager)->putJson('/api/employees/stf_299', $this->employee())->assertCreated()
            ->assertJsonFragment(['id' => 'stf_299', 'phone' => '98450 00299', 'initials' => 'RT', 'role' => 'waiter']);
        $user = User::where('staff_code', 'stf_299')->first();
        $this->assertSame('9845000299', $user->phone);
        $this->assertNull($user->pin);
        $this->assertFalse(Hash::check('', $user->password));
        $this->assertSame($this->kor->id, $user->branch_id);

        $this->putJson('/api/employees/stf_300', $this->employee(['email' => 'other@x.example']))->assertStatus(422)
            ->assertJsonPath('errors.phone.0', 'Another employee has this number.');
        $this->putJson('/api/employees/stf_300', $this->employee(['name' => 'Ravi', 'phone' => '98450 00300', 'email' => 'other@x.example']))->assertStatus(422)
            ->assertJsonPath('errors.name.0', 'Enter first and last name.');
    }

    public function test_a_manager_cannot_raise_their_own_power(): void
    {
        $this->as(StaffRole::Manager);
        $me = auth()->user();
        $this->putJson('/api/employees/stf_299', $this->employee(['role' => 'owner']))->assertForbidden();
        $this->putJson("/api/employees/{$me->staff_code}", $this->employee(['role' => 'cashier', 'email' => $me->email, 'phone' => '98450 00298']))->assertStatus(422)
            ->assertJsonPath('errors.role.0', 'You cannot change your own role.');
        $this->putJson('/api/roles/manager/permissions/settings.edit', ['enabled' => true])->assertForbidden();
        $this->putJson('/api/roles/cashier/permissions/settings.edit', ['enabled' => true])->assertForbidden();
        $this->putJson('/api/roles/owner/permissions/menu.edit', ['enabled' => false])->assertStatus(422);
    }

    public function test_role_permissions_change_what_staff_can_do(): void
    {
        $cashier = $this->as(StaffRole::Cashier);
        $cashierUser = auth()->user();
        $this->assertFalse($cashierUser->hasPermission('pos.refund'));

        $this->as(StaffRole::Manager)->putJson('/api/roles/cashier/permissions/pos.refund', ['enabled' => true])->assertOk()
            ->assertJsonPath('data.rolePermissions.cashier', ['pos.billing', 'pos.discount', 'pos.refund', 'kitchen.view']);
        $this->assertTrue($cashierUser->fresh()->hasPermission('pos.refund'));

        $this->putJson('/api/roles/cashier/permissions/pos.refund', ['enabled' => false])->assertOk();
        $this->assertFalse($cashierUser->fresh()->hasPermission('pos.refund'));
    }

    public function test_there_is_always_an_active_owner(): void
    {
        $this->as(StaffRole::Owner);
        $owner = auth()->user();
        $this->putJson("/api/employees/{$owner->staff_code}", $this->employee(['role' => 'owner', 'email' => $owner->email, 'active' => false]))->assertStatus(422)
            ->assertJsonPath('errors.active.0', 'You cannot turn off your own account.');

        $other = User::factory()->role(StaffRole::Owner)->create(['staff_code' => 'stf_900', 'phone' => '9845000900']);
        $other->update(['is_active' => false]);
        $this->putJson('/api/employees/stf_900', $this->employee(['role' => 'owner', 'email' => $other->email, 'phone' => '98450 00900', 'active' => true]))->assertOk();
        // Two active owners now: the other one may be turned off again.
        $this->putJson('/api/employees/stf_900', $this->employee(['role' => 'manager', 'email' => $other->email, 'phone' => '98450 00900', 'active' => true]))->assertOk();
    }

    public function test_clock_in_and_out(): void
    {
        $this->as(StaffRole::Manager);
        $waiter = User::factory()->role(StaffRole::Waiter)->create(['staff_code' => 'stf_250', 'branch_id' => $this->kor->id]);

        $this->postJson('/api/employees/stf_250/clock-in', ['id' => 'sh_t1'])->assertOk()
            ->assertJsonFragment(['id' => 'sh_t1', 'employeeId' => 'stf_250', 'clockOut' => null]);
        $this->postJson('/api/employees/stf_250/clock-in', ['id' => 'sh_t1'])->assertOk();
        $this->postJson('/api/employees/stf_250/clock-in', ['id' => 'sh_t2'])->assertStatus(409)->assertJsonPath('message', "{$waiter->name} is already clocked in.");
        $this->postJson('/api/employees/stf_250/clock-out')->assertOk();
        $this->postJson('/api/employees/stf_250/clock-out')->assertStatus(409);
        $this->assertNotNull(Attendance::where('public_id', 'sh_t1')->value('clock_out'));

        $this->as(StaffRole::Cashier)->postJson('/api/employees/stf_250/clock-in', ['id' => 'sh_t3'])->assertForbidden();
    }
}
