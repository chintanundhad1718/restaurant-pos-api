<?php

namespace Tests\Feature\Auth;

use App\Enums\StaffRole;
use App\Http\Controllers\PasswordController;
use App\Models\LoginAttempt;
use App\Models\User;
use App\Notifications\PasswordChanged;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

class PasswordChangeTest extends AuthTestCase
{
    private const NEW = 'new-pass-2026';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    /** A real request loads the user again; tests keep the guard in memory unless it is cleared. */
    private function freshRequest(): void
    {
        $this->app['auth']->forgetGuards();
    }

    private function login(User $user, string $password = 'password'): void
    {
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => $password])->assertOk();
    }

    private function change(string $id, string $password = self::NEW, ?string $confirm = null)
    {
        return $this->putJson("/api/employees/{$id}/password", ['password' => $password, 'password_confirmation' => $confirm ?? $password]);
    }

    public function test_the_owner_changes_anyones_password_but_not_their_own_here(): void
    {
        $owner = $this->staff('stf_own', StaffRole::Owner);
        $otherOwner = $this->staff('stf_own2', StaffRole::Owner);
        $cashier = $this->staff('stf_csh', StaffRole::Cashier, ['failed_pin_attempts' => 3, 'locked_until' => now()->addMinutes(5)]);
        $this->login($owner);

        $this->change('stf_csh')->assertOk()->assertJsonPath('message', "Password changed for {$cashier->name}. They are logged out on other devices.");
        $cashier->refresh();
        $this->assertTrue(Hash::check(self::NEW, $cashier->password));
        $this->assertNull($cashier->locked_until);
        $this->assertSame(0, $cashier->failed_pin_attempts);

        $this->change('stf_own2')->assertOk();
        $this->assertTrue(Hash::check(self::NEW, $otherOwner->fresh()->password));

        $this->change('stf_own')->assertForbidden();

        $row = LoginAttempt::where('user_id', $cashier->id)->where('method', 'pwd_admin')->firstOrFail();
        $this->assertSame($owner->id, $row->actor_id);
        Notification::assertSentTo($cashier, PasswordChanged::class);
    }

    public function test_a_manager_changes_anyones_password_except_an_owners(): void
    {
        $owner = $this->staff('stf_own', StaffRole::Owner);
        $this->staff('stf_mgr2', StaffRole::Manager);
        $this->staff('stf_wtr', StaffRole::Waiter);
        $this->login($this->staff('stf_mgr', StaffRole::Manager));

        $this->change('stf_wtr')->assertOk();
        $this->change('stf_mgr2')->assertOk();
        $this->change('stf_own')->assertForbidden()->assertJsonPath('message', "Only the owner can change an owner's password.");
        $this->assertTrue(Hash::check('password', $owner->fresh()->password));
    }

    public function test_other_roles_cannot_change_passwords_and_input_is_checked(): void
    {
        $this->staff('stf_wtr', StaffRole::Waiter);
        $this->login($this->staff('stf_csh', StaffRole::Cashier));
        $this->change('stf_wtr')->assertForbidden();

        $this->postJson('/api/auth/logout');
        $this->freshRequest();
        $this->login($this->staff('stf_mgr', StaffRole::Manager));
        $this->change('stf_wtr', 'short')->assertStatus(422)->assertJsonValidationErrors(['password' => 'Password must be at least 8 characters.']);
        $this->change('stf_wtr', self::NEW, 'other-pass-1')->assertStatus(422)->assertJsonValidationErrors(['password' => 'The two passwords are not the same.']);
        $this->change('stf_nobody')->assertNotFound();
    }

    public function test_a_changed_password_logs_out_other_sessions(): void
    {
        $cashier = $this->staff('stf_csh', StaffRole::Cashier);
        $this->login($cashier);
        $this->getJson('/api/me')->assertOk();

        // Someone else changes the password (for example the owner on another device).
        $cashier->password = self::NEW;
        $cashier->save();

        $this->freshRequest();
        $this->getJson('/api/me')->assertUnauthorized();
        $this->login($cashier, self::NEW);
    }

    public function test_staff_change_their_own_password_and_stay_logged_in(): void
    {
        $cashier = $this->staff('stf_csh', StaffRole::Cashier);
        $this->login($cashier);
        $body = ['current_password' => 'password', 'password' => self::NEW, 'password_confirmation' => self::NEW];

        $this->putJson('/api/me/password', [...$body, 'current_password' => 'wrong-one'])
            ->assertStatus(422)->assertJsonValidationErrors(['current_password' => 'The current password is wrong.']);
        $this->putJson('/api/me/password', [...$body, 'password' => 'password', 'password_confirmation' => 'password'])
            ->assertStatus(422)->assertJsonValidationErrors(['password' => 'Choose a password that is different from the current one.']);

        $this->putJson('/api/me/password', $body)->assertOk()->assertJsonPath('message', 'Your password has been changed.');
        $this->freshRequest();
        $this->getJson('/api/me')->assertOk();
        $this->assertTrue(Hash::check(self::NEW, $cashier->fresh()->password));
        Notification::assertSentTo($cashier, PasswordChanged::class);

        $this->postJson('/api/auth/logout');
        $this->postJson('/api/auth/login', ['email' => $cashier->email, 'password' => 'password'])->assertStatus(422);
        $this->login($cashier, self::NEW);
    }

    public function test_too_many_wrong_current_passwords_are_refused(): void
    {
        $this->login($this->staff('stf_csh', StaffRole::Cashier));
        $wrong = ['current_password' => 'wrong-one', 'password' => self::NEW, 'password_confirmation' => self::NEW];
        for ($i = 0; $i < 5; $i++) {
            $this->putJson('/api/me/password', $wrong)->assertStatus(422);
        }
        $this->putJson('/api/me/password', [...$wrong, 'current_password' => 'password'])->assertStatus(429);
    }

    public function test_a_forgotten_password_is_reset_with_the_email_link(): void
    {
        $cashier = $this->staff('stf_csh', StaffRole::Cashier);
        $sent = PasswordController::SENT_MESSAGE;

        // Same answer for a staff email, an unknown email and an inactive account.
        $this->postJson('/api/auth/forgot-password', ['email' => 'STF_CSH@test.local'])->assertOk()->assertJsonPath('message', $sent);
        $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@test.local'])->assertOk()->assertJsonPath('message', $sent);
        $inactive = $this->staff('stf_old', StaffRole::Waiter, ['is_active' => false]);
        $this->postJson('/api/auth/forgot-password', ['email' => $inactive->email])->assertOk()->assertJsonPath('message', $sent);
        Notification::assertNotSentTo($inactive, ResetPassword::class);

        $token = null;
        Notification::assertSentTo($cashier, ResetPassword::class, function (ResetPassword $n) use (&$token, $cashier) {
            $token = $n->token;
            $url = $n->toMail($cashier)->actionUrl;

            return str_starts_with($url, 'http://localhost:3000/reset-password?token=') && str_contains($url, 'email=stf_csh%40test.local');
        });

        $reset = fn (string $t, string $email = 'stf_csh@test.local') => $this->postJson('/api/auth/reset-password', [
            'token' => $t, 'email' => $email, 'password' => self::NEW, 'password_confirmation' => self::NEW,
        ]);
        $reset('not-the-token')->assertStatus(422)->assertJsonValidationErrors(['token' => 'This reset link is not valid or has expired. Ask for a new one.']);
        $reset($token, 'other@test.local')->assertStatus(422);
        $reset($token)->assertOk()->assertJsonPath('message', 'Your password has been reset. You can log in now.');
        // The link works once.
        $reset($token)->assertStatus(422);

        $this->login($cashier, self::NEW);
        $this->assertSame(2, LoginAttempt::where('user_id', $cashier->id)->whereIn('method', ['reset_link', 'pwd_reset'])->where('succeeded', true)->count());
    }

    public function test_reset_links_expire(): void
    {
        $cashier = $this->staff('stf_csh', StaffRole::Cashier);
        $this->postJson('/api/auth/forgot-password', ['email' => $cashier->email])->assertOk();
        $token = null;
        Notification::assertSentTo($cashier, ResetPassword::class, function (ResetPassword $n) use (&$token) {
            $token = $n->token;

            return true;
        });

        $this->travel(61)->minutes();
        $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => $cashier->email, 'password' => self::NEW, 'password_confirmation' => self::NEW])
            ->assertStatus(422);
        $this->assertTrue(Hash::check('password', $cashier->fresh()->password));
    }
}
