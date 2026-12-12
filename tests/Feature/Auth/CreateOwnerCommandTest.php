<?php

namespace Tests\Feature\Auth;

use App\Enums\StaffRole;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class CreateOwnerCommandTest extends AuthTestCase
{
    private const PASSWORD = 'owner-pass-123';

    public function test_it_creates_an_owner_who_can_log_in(): void
    {
        $this->artisan('pos:create-owner', ['--name' => 'Asha Menon', '--email' => 'Asha@Restaurant.Test', '--phone' => '+91 98450 11111'])
            ->expectsQuestion('Password (at least 8 characters)', self::PASSWORD)
            ->expectsQuestion('Type the password again', self::PASSWORD)
            ->expectsQuestion('PIN for switching user, 4 to 6 digits (optional, press Enter to skip)', '4821')
            ->expectsOutputToContain('Owner created: Asha Menon <asha@restaurant.test>')
            ->assertSuccessful();

        $owner = User::where('email', 'asha@restaurant.test')->firstOrFail();
        $this->assertSame(StaffRole::Owner, $owner->role);
        $this->assertTrue($owner->is_active);
        $this->assertSame($this->branch->id, $owner->branch_id);
        $this->assertSame('9845011111', $owner->phone);
        $this->assertMatchesRegularExpression('/^stf_[a-z0-9]{10}$/', $owner->staff_code);
        $this->assertTrue(Hash::check(self::PASSWORD, $owner->password));
        $this->assertTrue(Hash::check('4821', $owner->pin));
        $this->assertNotNull($owner->joined_on);

        $this->postJson('/api/auth/login', ['email' => 'asha@restaurant.test', 'password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('data.role', 'owner');
    }

    public function test_it_asks_for_missing_details_and_the_branch(): void
    {
        Branch::create(['code' => 'TST-02', 'name' => 'Second Branch', 'city' => 'Mysuru', 'is_active' => true]);

        $this->artisan('pos:create-owner')
            ->expectsChoice('Home branch', 'TST-02 (Second Branch)', ['TST-01 (Test Branch)', 'TST-02 (Second Branch)'])
            ->expectsQuestion('Full name', 'Ravi Rao')
            ->expectsQuestion('Login email', 'ravi@restaurant.test')
            ->expectsQuestion('Mobile number (optional, press Enter to skip)', '')
            ->expectsQuestion('Password (at least 8 characters)', self::PASSWORD)
            ->expectsQuestion('Type the password again', self::PASSWORD)
            ->expectsQuestion('PIN for switching user, 4 to 6 digits (optional, press Enter to skip)', '')
            ->assertSuccessful();

        $owner = User::where('email', 'ravi@restaurant.test')->firstOrFail();
        $this->assertSame('TST-02', $owner->branch->code);
        $this->assertNull($owner->phone);
        $this->assertNull($owner->pin);
    }

    public function test_bad_details_save_nothing(): void
    {
        $this->staff('stf_old', StaffRole::Cashier, ['email' => 'taken@restaurant.test', 'phone' => '9845022222']);
        $base = ['--name' => 'Asha Menon', '--email' => 'new@restaurant.test', '--phone' => ''];

        $this->artisan('pos:create-owner', [...$base, '--email' => 'taken@restaurant.test'])
            ->expectsOutputToContain('Another staff member already uses this email.')->assertFailed();
        $this->artisan('pos:create-owner', [...$base, '--phone' => '98450 22222'])
            ->expectsOutputToContain('Another staff member already uses this mobile number.')->assertFailed();
        $this->artisan('pos:create-owner', [...$base, '--phone' => '12345'])
            ->expectsOutputToContain('Enter a valid 10-digit mobile number.')->assertFailed();
        $this->artisan('pos:create-owner', [...$base, '--branch' => 'NOPE'])
            ->expectsOutputToContain('No branch with code "NOPE"')->assertFailed();
        $this->artisan('pos:create-owner', $base)
            ->expectsQuestion('Password (at least 8 characters)', 'short')
            ->expectsOutputToContain('Password must be at least 8 characters.')->assertFailed();
        $this->artisan('pos:create-owner', $base)
            ->expectsQuestion('Password (at least 8 characters)', self::PASSWORD)
            ->expectsQuestion('Type the password again', 'something-else')
            ->expectsOutputToContain('The two passwords are not the same.')->assertFailed();
        $this->artisan('pos:create-owner', $base)
            ->expectsQuestion('Password (at least 8 characters)', self::PASSWORD)
            ->expectsQuestion('Type the password again', self::PASSWORD)
            ->expectsQuestion('PIN for switching user, 4 to 6 digits (optional, press Enter to skip)', '12ab')
            ->expectsOutputToContain('PIN must be 4 to 6 digits.')->assertFailed();

        $this->assertDatabaseMissing('users', ['email' => 'new@restaurant.test']);
        $this->assertSame(0, User::where('role', StaffRole::Owner->value)->count());
    }

    public function test_it_needs_a_branch(): void
    {
        User::query()->delete();
        Branch::query()->delete();

        $this->artisan('pos:create-owner', ['--name' => 'Asha Menon', '--email' => 'asha@restaurant.test'])
            ->expectsOutputToContain('No branch found.')->assertFailed();
    }
}
