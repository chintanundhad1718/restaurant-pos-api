<?php

namespace App\Http\Controllers;

use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\PinSwitchRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\StaffAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function __construct(private readonly StaffAuthService $auth) {}

    /** POST /api/auth/login: email and password login. */
    public function login(LoginRequest $request): UserResource
    {
        $user = $this->auth->loginWithPassword($request, $request->validated('email'), $request->validated('password'));

        return new UserResource($user->load('branch'));
    }

    /** POST /api/auth/pin: switch the session to another staff member of the same branch. */
    public function pin(PinSwitchRequest $request): UserResource
    {
        $user = $this->auth->switchWithPin($request, $request->user(), $request->validated('staff_code'), $request->validated('pin'));

        return new UserResource($user->load('branch'));
    }

    /** GET /api/auth/staff: active staff of the current branch, for the PIN switch tiles. */
    public function staff(Request $request): JsonResponse
    {
        $staff = User::where('branch_id', $request->user()->branch_id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'staff_code' => $user->staff_code,
                'name' => $user->name,
                'initials' => $user->initials(),
                'role' => $user->role->value,
                'role_label' => $user->role->label(),
                'has_pin' => $user->pin !== null,
            ]);

        return response()->json(['data' => $staff]);
    }

    /** POST /api/auth/logout */
    public function logout(Request $request): JsonResponse
    {
        $this->auth->logout($request);

        return response()->json(['message' => 'Logged out.']);
    }

    /** GET /api/me: the logged in staff member. */
    public function me(Request $request): UserResource
    {
        return new UserResource($request->user()->load('branch'));
    }
}
