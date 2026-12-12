<?php

namespace Tests\Feature\Auth;

use App\Enums\StaffRole;
use App\Models\Branch;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Shared setup for the auth tests. Requests carry the frontend Origin so
 * Sanctum treats them as SPA requests with a session.
 */
abstract class AuthTestCase extends TestCase
{
    use RefreshDatabase;

    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->branch = Branch::create(['code' => 'TST-01', 'name' => 'Test Branch', 'city' => 'Bengaluru', 'is_active' => true]);
        $this->withHeaders(['Origin' => 'http://localhost:3000', 'Accept' => 'application/json']);
    }

    protected function staff(string $code, StaffRole $role = StaffRole::Cashier, array $extra = []): User
    {
        return User::factory()->role($role)->create([
            'staff_code' => $code,
            'branch_id' => $this->branch->id,
            'email' => strtolower($code).'@test.local',
            ...$extra,
        ]);
    }
}
