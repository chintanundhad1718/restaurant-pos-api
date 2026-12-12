<?php

namespace Database\Seeders;

use App\Models\RolePermission;
use Illuminate\Database\Seeder;

class RolePermissionSeeder extends Seeder
{
    /**
     * Starting permissions per role from config/pos.php. Safe to run again.
     */
    public function run(): void
    {
        foreach (config('pos.default_role_permissions') as $role => $permissions) {
            foreach ($permissions as $permission) {
                RolePermission::firstOrCreate(['role' => $role, 'permission' => $permission]);
            }
        }
    }
}
