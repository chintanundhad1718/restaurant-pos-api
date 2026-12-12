<?php

namespace Tests\Feature\Catalog;

use App\Enums\StaffRole;
use App\Models\Branch;
use App\Models\User;
use Database\Seeders\BranchSeeder;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Seeds branches, role permissions and the sample catalog, and gives a helper
 * to act as a staff member of the Koramangala branch (br_kor).
 */
abstract class CatalogTestCase extends TestCase
{
    use RefreshDatabase;

    protected Branch $kor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([BranchSeeder::class, RolePermissionSeeder::class, CatalogSeeder::class]);
        $this->kor = Branch::where('public_id', 'br_kor')->firstOrFail();
        $this->withHeaders(['Origin' => 'http://localhost:3000', 'Accept' => 'application/json']);
    }

    protected function as(StaffRole $role, ?Branch $branch = null): static
    {
        $user = User::factory()->role($role)->create([
            'staff_code' => 'tst_'.$role->value.'_'.User::count(),
            'branch_id' => ($branch ?? $this->kor)->id,
        ]);

        return $this->actingAs($user, 'web');
    }
}
