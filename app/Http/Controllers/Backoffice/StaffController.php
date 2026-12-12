<?php

namespace App\Http\Controllers\Backoffice;

use App\Enums\StaffRole;
use App\Models\Attendance;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\Live;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Employees (the users table), role permissions and clock in / clock out.
 *
 * Rules that stop a manager from giving themselves more power:
 * - only the owner may create, edit or appoint an owner;
 * - nobody changes their own role or turns off their own account;
 * - nobody changes the permissions of their own role, or gives a permission they do not have;
 * - there is always at least one active owner.
 *
 * Passwords are changed in PasswordController. PINs are set with: php artisan pos:staff-credentials
 */
class StaffController extends BackofficeController
{
    /** PUT /api/employees/{id}: id is the staff code, for example stf_206. */
    public function save(Request $request, string $id): JsonResponse
    {
        $branch = $this->branch($request);
        abort_unless((bool) preg_match('/^[a-z0-9_]{3,20}$/', $id), 404, 'Not found.');
        $actor = $request->user();
        $employee = User::where('staff_code', $id)->first() ?? new User(['staff_code' => $id]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', 'regex:/^\S+(\s+\S+)+$/'],
            'role' => ['required', Rule::enum(StaffRole::class)],
            'phone' => ['required', 'string', 'max:20', Phone::mobileRule()],
            'email' => ['required', 'email', 'max:120', Rule::unique('users', 'email')->ignore($employee->id)],
            'active' => ['required', 'boolean'],
        ], [
            'name.regex' => 'Enter first and last name.',
            'email.email' => 'Enter a valid email.',
            'email.unique' => 'Another employee has this email.',
        ]);

        $role = StaffRole::from($data['role']);
        $phone = Phone::mobile($data['phone']);
        if (User::where('phone', $phone)->where('id', '!=', $employee->id ?? 0)->exists()) {
            return $this->invalid('phone', 'Another employee has this number.');
        }

        $isOwner = $actor->role === StaffRole::Owner;
        if (! $isOwner && ($role === StaffRole::Owner || $employee->role === StaffRole::Owner)) {
            abort(403, 'Only the owner can change owner accounts.');
        }
        if ($employee->is($actor) && $role !== $actor->role) {
            return $this->invalid('role', 'You cannot change your own role.');
        }
        if ($employee->is($actor) && ! $data['active']) {
            return $this->invalid('active', 'You cannot turn off your own account.');
        }

        DB::transaction(function () use ($employee, $data, $role, $phone, $branch) {
            // Keep at least one active owner. Locked, so two changes at once cannot both pass.
            $owners = User::where('role', StaffRole::Owner->value)->where('is_active', true)->lockForUpdate()->pluck('id');
            $wasActiveOwner = $employee->exists && $employee->role === StaffRole::Owner && $employee->is_active;
            $staysActiveOwner = $role === StaffRole::Owner && $data['active'];
            if ($wasActiveOwner && ! $staysActiveOwner && $owners->count() <= 1) {
                abort(422, 'Keep at least one active owner. Make someone else owner first.');
            }

            $employee->fill([
                'name' => trim(preg_replace('/\s+/', ' ', $data['name'])),
                'role' => $role,
                'phone' => $phone,
                'email' => Str::lower(trim($data['email'])),
                'is_active' => $data['active'],
            ]);
            if (! $employee->exists) {
                // No usable password yet: the owner or a manager sets one on the Staff screen (PasswordController).
                $employee->password = Str::random(48);
                $employee->branch_id = $branch->id;
                $employee->joined_on = now(config('pos.timezone'))->toDateString();
            }
            $employee->save();
        });

        Live::backofficeChanged('staff');

        return $this->snapshot($request, $branch, $employee->wasRecentlyCreated ? 201 : 200);
    }

    /** PUT /api/roles/{role}/permissions/{permission} with {"enabled": true|false} */
    public function permission(Request $request, string $role, string $permission): JsonResponse
    {
        $branch = $this->branch($request);
        $target = StaffRole::tryFrom($role);
        abort_if($target === null || ! array_key_exists($permission, config('pos.permissions')), 404, 'Not found.');
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $actor = $request->user();

        abort_if($target === StaffRole::Owner, 422, 'The owner always has every permission.');
        abort_if($target === $actor->role, 403, 'You cannot change the permissions of your own role.');
        abort_if($data['enabled'] && ! $actor->hasPermission($permission), 403, 'You cannot give a permission you do not have.');

        if ($data['enabled']) {
            RolePermission::firstOrCreate(['role' => $target->value, 'permission' => $permission]);
        } else {
            RolePermission::where('role', $target->value)->where('permission', $permission)->delete();
        }

        Live::backofficeChanged('roles');

        return $this->snapshot($request, $branch);
    }

    /** POST /api/employees/{id}/clock-in with {"id": "sh_..."} */
    public function clockIn(Request $request, string $id): JsonResponse
    {
        $branch = $this->branch($request);
        $data = $request->validate(['id' => ['required', 'string', 'regex:/^[A-Za-z0-9_\-]{1,40}$/']]);
        $employee = User::where('staff_code', $id)->firstOrFail();

        if (! Attendance::where('public_id', $data['id'])->exists()) {
            abort_unless($employee->is_active, 422, "{$employee->name} is not active.");
            DB::transaction(function () use ($employee, $branch, $data) {
                User::whereKey($employee->id)->lockForUpdate()->first();
                abort_if(Attendance::where('user_id', $employee->id)->whereNull('clock_out')->exists(), 409, "{$employee->name} is already clocked in.");
                Attendance::create([
                    'public_id' => $data['id'],
                    'user_id' => $employee->id,
                    'branch_id' => $branch->id,
                    'clock_in' => now(),
                ]);
            });
            Live::backofficeChanged('staff', $branch);
        }

        return $this->snapshot($request, $branch);
    }

    /** POST /api/employees/{id}/clock-out */
    public function clockOut(Request $request, string $id): JsonResponse
    {
        $branch = $this->branch($request);
        $employee = User::where('staff_code', $id)->firstOrFail();

        $closed = Attendance::where('user_id', $employee->id)->whereNull('clock_out')->update(['clock_out' => now()]);
        abort_if($closed === 0, 409, "{$employee->name} is not clocked in.");
        Live::backofficeChanged('staff', $branch);

        return $this->snapshot($request, $branch);
    }

    private function invalid(string $field, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }
}
