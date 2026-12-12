<?php

namespace App\Http\Controllers;

use App\Enums\StaffRole;
use App\Models\User;
use App\Notifications\PasswordChanged;
use App\Services\StaffAuthService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Password changes and resets.
 *
 * - A staff member changes their own password (needs the current one).
 * - The owner changes anyone's password; a manager (any role with staff.manage)
 *   changes anyone's except an owner's. Nobody uses this for their own account.
 * - Anyone resets a forgotten password with an email link (Laravel password broker).
 *
 * After any change, other sessions of that staff member stop working: Sanctum's
 * AuthenticateSession compares the password hash saved in each session. Every
 * change is written to login_attempts.
 */
class PasswordController extends Controller
{
    /** Wrong current passwords allowed per minute before the change is refused for a while. */
    public const CHANGE_TRIES_PER_MINUTE = 5;

    public const SENT_MESSAGE = 'If this email belongs to an active staff account, a reset link has been sent. Check your inbox and spam folder.';

    public const BAD_LINK_MESSAGE = 'This reset link is not valid or has expired. Ask for a new one.';

    public function __construct(private readonly StaffAuthService $auth) {}

    /** PUT /api/me/password with current_password, password, password_confirmation */
    public function changeOwn(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            ...self::newPasswordRules(),
        ], self::messages() + ['current_password.required' => 'Enter your current password.']);

        $key = 'pwd-change:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::CHANGE_TRIES_PER_MINUTE)) {
            throw ValidationException::withMessages([
                'current_password' => 'Too many tries. Please wait '.RateLimiter::availableIn($key).' seconds.',
            ])->status(429);
        }
        if (! Hash::check($data['current_password'], $user->password)) {
            RateLimiter::hit($key, 60);
            $this->auth->record($request, $user, $user->email, 'pwd_change', false);
            throw ValidationException::withMessages(['current_password' => 'The current password is wrong.']);
        }
        if (Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => 'Choose a password that is different from the current one.']);
        }

        RateLimiter::clear($key);
        $user->password = $data['password'];
        $user->save();
        // This session stays logged in: AuthenticateSession saves the new hash in it after this request.
        $this->auth->record($request, $user, $user->email, 'pwd_change', true);
        $this->tell($user, null);

        return response()->json(['message' => 'Your password has been changed.']);
    }

    /** PUT /api/employees/{id}/password with password, password_confirmation. Needs staff.manage. */
    public function changeEmployee(Request $request, string $id): JsonResponse
    {
        $actor = $request->user();
        $employee = User::where('staff_code', $id)->first();
        abort_if($employee === null, 404, 'Not found.');
        abort_if($employee->is($actor), 403, 'Use "Change my password" in your user menu for your own account.');
        abort_if(
            $employee->role === StaffRole::Owner && $actor->role !== StaffRole::Owner,
            403,
            "Only the owner can change an owner's password.",
        );

        $data = $request->validate(self::newPasswordRules(), self::messages());

        $employee->password = $data['password'];
        // A new password also ends a PIN lock, like php artisan pos:staff-credentials.
        $employee->failed_pin_attempts = 0;
        $employee->locked_until = null;
        $employee->save();

        $this->auth->record($request, $employee, $employee->email, 'pwd_admin', true, $actor);
        $this->tell($employee, $actor->name);

        return response()->json(['message' => "Password changed for {$employee->name}. They are logged out on other devices."]);
    }

    /**
     * POST /api/auth/forgot-password with email. Always gives the same answer, so
     * nobody can find out which emails belong to staff. Inactive accounts get no email.
     */
    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(
            ['email' => ['required', 'string', 'email', 'max:120']],
            ['email.required' => 'Enter your email address.', 'email.email' => 'Enter a valid email address, like name@restaurant.com.'],
        );
        $email = Str::lower(trim($data['email']));

        try {
            $status = Password::sendResetLink(['email' => $email, 'is_active' => true]);
        } catch (Throwable $e) {
            // Mail server down or not set up: log it, and still give the usual answer.
            Log::error('Password reset email could not be sent.', ['error' => $e->getMessage()]);
            $status = 'mail_failed';
        }

        $user = User::where('email', $email)->first();
        $this->auth->record($request, $user, $email, 'reset_link', $status === Password::RESET_LINK_SENT);

        return response()->json(['message' => self::SENT_MESSAGE]);
    }

    /** POST /api/auth/reset-password with token, email, password, password_confirmation */
    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:200'],
            'email' => ['required', 'string', 'email', 'max:120'],
            ...self::newPasswordRules(),
        ], self::messages() + ['token.required' => self::BAD_LINK_MESSAGE, 'email.required' => self::BAD_LINK_MESSAGE, 'email.email' => self::BAD_LINK_MESSAGE]);
        $email = Str::lower(trim($data['email']));

        $status = Password::reset(
            ['email' => $email, 'is_active' => true, 'token' => $data['token'], 'password' => $data['password']],
            function (User $user, string $password) {
                $user->password = $password;
                $user->failed_pin_attempts = 0;
                $user->locked_until = null;
                $user->setRememberToken(Str::random(60));
                $user->save();
                event(new PasswordReset($user));
            },
        );

        $user = User::where('email', $email)->first();
        $ok = $status === Password::PASSWORD_RESET;
        $this->auth->record($request, $user, $email, 'pwd_reset', $ok);

        if (! $ok) {
            throw ValidationException::withMessages(['token' => self::BAD_LINK_MESSAGE]);
        }
        $this->tell($user, null);

        return response()->json(['message' => 'Your password has been reset. You can log in now.']);
    }

    /** @return array<string, array<int, string>> */
    private static function newPasswordRules(): array
    {
        return ['password' => ['required', 'string', 'min:8', 'max:100', 'confirmed']];
    }

    /** @return array<string, string> */
    private static function messages(): array
    {
        return [
            'password.required' => 'Enter a new password.',
            'password.min' => 'Password must be at least 8 characters.',
            'password.max' => 'Password must be 100 characters or less.',
            'password.confirmed' => 'The two passwords are not the same.',
        ];
    }

    /** Emails the staff member about the change. A mail problem must not undo the change. */
    private function tell(User $user, ?string $changedBy): void
    {
        try {
            $user->notify(new PasswordChanged($changedBy));
        } catch (Throwable $e) {
            Log::error('Password changed email could not be sent.', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }
}
