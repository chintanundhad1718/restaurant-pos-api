<?php

namespace Database\Seeders;

use App\Enums\StaffRole;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class StaffSeeder extends Seeder
{
    /**
     * Same staff as src/data/backoffice.ts in the frontend, all at the Koramangala branch.
     *
     * No usable password or PIN is created here. Each account gets a random password
     * that nobody knows. Set real login details with: php artisan pos:staff-credentials
     */
    public function run(): void
    {
        $branchId = Branch::where('code', 'BLR-KOR')->value('id');

        $staff = [
            ['stf_101', 'Kiran Bhat', StaffRole::Owner, '9845000101', true],
            ['stf_102', 'Manoj Shetty', StaffRole::Manager, '9845000102', true],
            ['stf_104', 'Priya Nair', StaffRole::Cashier, '9845000104', true],
            ['stf_105', 'Deepak Joshi', StaffRole::Cashier, '9845000105', true],
            ['stf_201', 'Rahul Verma', StaffRole::Waiter, '9845000201', true],
            ['stf_202', 'Anjali Rao', StaffRole::Waiter, '9845000202', true],
            ['stf_203', 'Vikram Singh', StaffRole::Waiter, '9845000203', true],
            ['stf_204', 'Sneha Iyer', StaffRole::Waiter, '9845000204', true],
            ['stf_301', 'Arun Kumar', StaffRole::Chef, '9845000301', true],
            ['stf_302', "Joseph D'Souza", StaffRole::Chef, '9845000302', true],
            ['stf_303', 'Faizal Ahmed', StaffRole::Chef, '9845000303', false],
        ];

        foreach ($staff as [$code, $name, $role, $phone, $active]) {
            $email = Str::lower(Str::before($name, ' ')).'@saffrontable.example';
            // Match by staff code or email, so running the seeder again never creates duplicates.
            $user = User::where('staff_code', $code)->orWhere('email', $email)->first() ?? new User;
            $user->fill([
                'staff_code' => $code,
                'branch_id' => $branchId,
                'name' => $name,
                'email' => $email,
                'role' => $role,
                'phone' => $phone,
                'is_active' => $active,
            ]);
            // Keep login details that were already set; new accounts get an unknown random password.
            if (! $user->exists) {
                $user->password = Str::random(48);
            }
            $user->save();
        }

        $this->command?->info('Staff created. Set a password or PIN with: php artisan pos:staff-credentials');
    }
}
