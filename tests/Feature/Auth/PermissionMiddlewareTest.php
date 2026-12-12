<?php

namespace Tests\Feature\Auth;

use App\Enums\StaffRole;
use Illuminate\Support\Facades\Route;

class PermissionMiddlewareTest extends AuthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // A route that exists only for this test.
        Route::middleware(['api', 'auth:sanctum', 'active.staff', 'permission:menu.edit'])
            ->get('/api/_test/menu-edit', fn () => ['ok' => true]);
    }

    public function test_staff_without_the_permission_gets_403(): void
    {
        $this->actingAs($this->staff('stf_400', StaffRole::Waiter), 'web')
            ->getJson('/api/_test/menu-edit')
            ->assertStatus(403)
            ->assertJsonPath('message', 'You do not have permission to do this.');
    }

    public function test_staff_with_the_permission_is_allowed(): void
    {
        $this->actingAs($this->staff('stf_401', StaffRole::Manager), 'web')
            ->getJson('/api/_test/menu-edit')
            ->assertOk();
    }

    public function test_owner_is_always_allowed(): void
    {
        $this->actingAs($this->staff('stf_402', StaffRole::Owner), 'web')
            ->getJson('/api/_test/menu-edit')
            ->assertOk();
    }

    public function test_guest_gets_401_not_403(): void
    {
        $this->getJson('/api/_test/menu-edit')->assertStatus(401);
    }
}
