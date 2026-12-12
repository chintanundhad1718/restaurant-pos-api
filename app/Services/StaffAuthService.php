<?php

namespace App\Services;

use App\Models\LoginAttempt;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Login rules for staff: password login, PIN switch and logout.
 *
 * Every attempt, good or bad, is written to the login_attempts table.
 */
class StaffAuthService
{
    /** Password tries allowed per email and IP in one minute. */
    public const LOGIN_TRIES_PER_MINUTE = 5;

    /** PIN tries allowed per session user and IP in one minute. */
    public const PIN_TRIES_PER_MINUTE = 10;

    /**
     * Log in with email and password and start a new session.
     *
     * @throws ValidationException when the email or password is wrong, or too many tries were made
     */
    public function loginWithPassword(Request $request, string $email, string $password): User
    {
        $email = Str::lower(trim($email));
        $throttleKey = 'login:'.$email.'|'.$request->ip();

        $this->ensureNotThrottled($throttleKey, 'email');

        $user = User::where('email', $email)->first();

        // Same message for an unknown email and a wrong password, so nobody can find out which emails exist.
        if ($user === null || ! Hash::check($password, $user->password)) {
            RateLimiter::hit($throttleKey, 60);
            $this->record($request, $user, $email, 'password', false);

            throw ValidationException::withMessages(['email' => 'The email or password is wrong.']);
        }

        $this->ensureCanLogIn($request, $user, $email, 'password', 'email');

        RateLimiter::clear($throttleKey);

        return $this->startSession($request, $user, $email, 'password');
    }

    /**
     * Switch the session to another staff member of the same branch using their staff code and PIN.
     * Too many wrong PINs in a row lock that staff member for a few minutes.
     *
     * @throws ValidationException when the staff code or PIN is wrong, or too many tries were made
     */
    public function switchWithPin(Request $request, User $current, string $staffCode, string $pin): User
    {
        $throttleKey = 'pin:'.$current->id.'|'.$request->ip();

        $this->ensureNotThrottled($throttleKey, 'pin');

        $target = User::where('staff_code', $staffCode)
            ->where('branch_id', $current->branch_id)
            ->first();

        if ($target === null) {
            RateLimiter::hit($throttleKey, 60);
            $this->record($request, null, $staffCode, 'pin', false);

            throw ValidationException::withMessages(['pin' => 'The staff code or PIN is wrong.']);
        }

        // Check the lock before the PIN, so a locked account cannot be guessed at.
        if ($target->isLocked()) {
            $this->record($request, $target, $staffCode, 'pin', false);
            $this->abortLocked($target);
        }

        if ($target->pin === null || ! Hash::check($pin, $target->pin)) {
            RateLimiter::hit($throttleKey, 60);
            $this->record($request, $target, $staffCode, 'pin', false);
            $this->countWrongPin($target);

            throw ValidationException::withMessages(['pin' => 'The staff code or PIN is wrong.']);
        }

        $this->ensureCanLogIn($request, $target, $staffCode, 'pin', 'pin');

        RateLimiter::clear($throttleKey);

        return $this->startSession($request, $target, $staffCode, 'pin');
    }

    /** End the session and make the old session id and CSRF token useless. */
    public function logout(Request $request): void
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /** Refuse inactive and locked accounts, after the secret was found to be correct. */
    private function ensureCanLogIn(Request $request, User $user, string $identifier, string $method, string $field): void
    {
        if (! $user->is_active) {
            $this->record($request, $user, $identifier, $method, false);

            throw ValidationException::withMessages([$field => 'This account is not active. Please ask a manager.']);
        }

        if ($user->isLocked()) {
            $this->record($request, $user, $identifier, $method, false);
            $this->abortLocked($user);
        }
    }

    private function startSession(Request $request, User $user, string $identifier, string $method): User
    {
        $user->forceFill([
            'failed_pin_attempts' => 0,
            'locked_until' => null,
            'last_login_at' => now(),
        ])->save();

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        $this->record($request, $user, $identifier, $method, true);

        return $user;
    }

    /** Add one wrong PIN. When the limit is reached, lock the account and answer with 423. */
    private function countWrongPin(User $user): void
    {
        $user->failed_pin_attempts++;

        if ($user->failed_pin_attempts >= config('pos.pin.max_attempts')) {
            $user->failed_pin_attempts = 0;
            $user->locked_until = now()->addMinutes(config('pos.pin.lock_minutes'));
            $user->save();

            $this->abortLocked($user);
        }

        $user->save();
    }

    private function abortLocked(User $user): never
    {
        $minutes = max(1, (int) ceil(now()->diffInSeconds($user->locked_until) / 60));

        abort(423, "This account is locked after too many wrong PINs. Try again in {$minutes} minute(s).");
    }

    private function ensureNotThrottled(string $key, string $field): void
    {
        $limit = $field === 'pin' ? self::PIN_TRIES_PER_MINUTE : self::LOGIN_TRIES_PER_MINUTE;

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            $seconds = RateLimiter::availableIn($key);

            throw ValidationException::withMessages([
                $field => "Too many tries. Please wait {$seconds} seconds.",
            ])->status(429);
        }
    }

    /**
     * Writes one row to login_attempts. Also used for password changes and resets
     * (method pwd_change, pwd_admin, reset_link, pwd_reset); actor is who made a
     * change for someone else.
     */
    public function record(Request $request, ?User $user, string $identifier, string $method, bool $succeeded, ?User $actor = null): void
    {
        LoginAttempt::create([
            'user_id' => $user?->id,
            'actor_id' => $actor?->id,
            'identifier' => Str::limit($identifier, 191, ''),
            'method' => $method,
            'succeeded' => $succeeded,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 255, ''),
        ]);
    }
}
