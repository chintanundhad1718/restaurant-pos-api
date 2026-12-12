<?php

namespace Tests\Feature\Auth;

use App\Enums\StaffRole;
use App\Models\Branch;
use App\Models\User;

class PinSwitchTest extends AuthTestCase
{
    private User $cashier;

    private User $waiter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cashier = $this->staff('stf_200', StaffRole::Cashier);
        $this->waiter = $this->staff('stf_201', StaffRole::Waiter, ['pin' => '4321']);
    }

    public function test_pin_switch_changes_the_session_user(): void
    {
        $this->actingAs($this->cashier, 'web')
            ->postJson('/api/auth/pin', ['staff_code' => 'stf_201', 'pin' => '4321'])
            ->assertOk()
            ->assertJsonPath('data.id', $this->waiter->id)
            ->assertJsonPath('data.role', 'waiter');

        $this->assertAuthenticatedAs($this->waiter, 'web');
        $this->assertDatabaseHas('login_attempts', ['user_id' => $this->waiter->id, 'method' => 'pin', 'succeeded' => true]);
    }

    public function test_pin_switch_needs_a_session(): void
    {
        $this->postJson('/api/auth/pin', ['staff_code' => 'stf_201', 'pin' => '4321'])->assertStatus(401);
    }

    public function test_pin_must_be_four_to_six_digits(): void
    {
        $this->actingAs($this->cashier, 'web')
            ->postJson('/api/auth/pin', ['staff_code' => 'stf_201', 'pin' => '12ab'])
            ->assertStatus(422)
            ->assertJsonPath('errors.pin.0', 'The PIN must be 4 to 6 digits.');
    }

    public function test_wrong_pin_is_refused_and_counted(): void
    {
        $this->actingAs($this->cashier, 'web')
            ->postJson('/api/auth/pin', ['staff_code' => 'stf_201', 'pin' => '0000'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('pin');

        $this->assertAuthenticatedAs($this->cashier, 'web');
        $this->assertSame(1, $this->waiter->fresh()->failed_pin_attempts);
    }

    public function test_five_wrong_pins_lock_the_account(): void
    {
        $this->actingAs($this->cashier, 'web');

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/auth/pin', ['staff_code' => 'stf_201', 'pin' => '0000'])->assertStatus(422);
        }
        $this->postJson('/api/auth/pin', ['staff_code' => 'stf_201', 'pin' => '0000'])->assertStatus(423);
        $this->assertTrue($this->waiter->fresh()->isLocked());

        // The right PIN and the right password are both refused while locked.
        $this->postJson('/api/auth/pin', ['staff_code' => 'stf_201', 'pin' => '4321'])->assertStatus(423);
        $this->postJson('/api/auth/login', ['email' => 'stf_201@test.local', 'password' => 'password'])->assertStatus(423);

        // After the lock time the right PIN works again and the counter is reset.
        $this->travel(config('pos.pin.lock_minutes') + 1)->minutes();
        $this->postJson('/api/auth/pin', ['staff_code' => 'stf_201', 'pin' => '4321'])->assertOk();
        $this->assertSame(0, $this->waiter->fresh()->failed_pin_attempts);
        $this->assertNull($this->waiter->fresh()->locked_until);
    }

    public function test_good_pin_resets_the_wrong_pin_count(): void
    {
        $this->waiter->forceFill(['failed_pin_attempts' => 3])->save();

        $this->actingAs($this->cashier, 'web')
            ->postJson('/api/auth/pin', ['staff_code' => 'stf_201', 'pin' => '4321'])
            ->assertOk();

        $this->assertSame(0, $this->waiter->fresh()->failed_pin_attempts);
    }

    public function test_staff_of_another_branch_cannot_be_switched_to(): void
    {
        $other = Branch::create(['code' => 'TST-02', 'name' => 'Other Branch', 'city' => 'Mumbai', 'is_active' => true]);
        User::factory()->create(['staff_code' => 'stf_300', 'branch_id' => $other->id, 'pin' => '5555']);

        $this->actingAs($this->cashier, 'web')
            ->postJson('/api/auth/pin', ['staff_code' => 'stf_300', 'pin' => '5555'])
            ->assertStatus(422);

        $this->assertAuthenticatedAs($this->cashier, 'web');
    }

    public function test_inactive_staff_cannot_be_switched_to(): void
    {
        $this->waiter->update(['is_active' => false]);

        $this->actingAs($this->cashier, 'web')
            ->postJson('/api/auth/pin', ['staff_code' => 'stf_201', 'pin' => '4321'])
            ->assertStatus(422);

        $this->assertAuthenticatedAs($this->cashier, 'web');
    }

    public function test_staff_list_shows_active_staff_of_the_branch_only(): void
    {
        $this->staff('stf_202', extra: ['is_active' => false]);
        $other = Branch::create(['code' => 'TST-02', 'name' => 'Other Branch', 'city' => 'Mumbai', 'is_active' => true]);
        User::factory()->create(['staff_code' => 'stf_300', 'branch_id' => $other->id]);

        $response = $this->actingAs($this->cashier, 'web')->getJson('/api/auth/staff');

        $response->assertOk();
        $this->assertEqualsCanonicalizing(['stf_200', 'stf_201'], array_column($response->json('data'), 'staff_code'));
        $this->assertArrayNotHasKey('email', $response->json('data.0'));
        $this->assertTrue(collect($response->json('data'))->firstWhere('staff_code', 'stf_201')['has_pin']);
    }
}
