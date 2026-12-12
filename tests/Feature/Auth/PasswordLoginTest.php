<?php

namespace Tests\Feature\Auth;

use App\Enums\StaffRole;
use App\Models\LoginAttempt;

class PasswordLoginTest extends AuthTestCase
{
    public function test_staff_can_log_in_with_email_and_password(): void
    {
        $user = $this->staff('stf_100', StaffRole::Manager, ['name' => 'Priya Nair']);

        $response = $this->postJson('/api/auth/login', ['email' => 'STF_100@test.local', 'password' => 'password']);

        $response->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.initials', 'PN')
            ->assertJsonPath('data.role', 'manager')
            ->assertJsonPath('data.branch.code', 'TST-01')
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.pin');
        $this->assertContains('staff.manage', $response->json('data.permissions'));
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('login_attempts', ['user_id' => $user->id, 'method' => 'password', 'succeeded' => true]);
    }

    public function test_wrong_password_and_unknown_email_get_the_same_answer(): void
    {
        $this->staff('stf_101');

        $wrongPassword = $this->postJson('/api/auth/login', ['email' => 'stf_101@test.local', 'password' => 'nope-nope']);
        $unknownEmail = $this->postJson('/api/auth/login', ['email' => 'nobody@test.local', 'password' => 'nope-nope']);

        $wrongPassword->assertStatus(422)->assertJsonValidationErrors('email');
        $unknownEmail->assertStatus(422);
        $this->assertSame($wrongPassword->json('errors.email'), $unknownEmail->json('errors.email'));
        $this->assertGuest('web');
        $this->assertSame(2, LoginAttempt::where('succeeded', false)->count());
    }

    public function test_inactive_staff_cannot_log_in(): void
    {
        $this->staff('stf_102', extra: ['is_active' => false]);

        $this->postJson('/api/auth/login', ['email' => 'stf_102@test.local', 'password' => 'password'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'This account is not active. Please ask a manager.');
        $this->assertGuest('web');
    }

    public function test_login_is_throttled_after_five_wrong_tries(): void
    {
        $this->staff('stf_103');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['email' => 'stf_103@test.local', 'password' => 'wrong-pass'])->assertStatus(422);
        }

        // Even the right password is refused until the minute is over.
        $this->postJson('/api/auth/login', ['email' => 'stf_103@test.local', 'password' => 'password'])->assertStatus(429);
        $this->assertGuest('web');

        $this->travel(61)->seconds();
        $this->postJson('/api/auth/login', ['email' => 'stf_103@test.local', 'password' => 'password'])->assertOk();
    }

    public function test_login_needs_email_and_password(): void
    {
        $this->postJson('/api/auth/login', [])->assertStatus(422)->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_me_needs_a_session(): void
    {
        $this->getJson('/api/me')->assertStatus(401);
    }

    public function test_me_returns_the_logged_in_staff(): void
    {
        $user = $this->staff('stf_104', StaffRole::Owner);

        $response = $this->actingAs($user, 'web')->getJson('/api/me');

        $response->assertOk()->assertJsonPath('data.staff_code', 'stf_104');
        $this->assertCount(count(config('pos.permissions')), $response->json('data.permissions'));
    }

    public function test_logout_ends_the_session(): void
    {
        $user = $this->staff('stf_105');
        $this->postJson('/api/auth/login', ['email' => 'stf_105@test.local', 'password' => 'password'])->assertOk();

        $this->postJson('/api/auth/logout')->assertOk();

        $this->assertGuest('web');

        // In tests the app is shared between requests, and Sanctum keeps the user it found
        // in memory. Clear it so the next request reads the session like a new HTTP request does.
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me')->assertStatus(401);
    }

    public function test_staff_set_inactive_during_a_session_is_logged_out(): void
    {
        $user = $this->staff('stf_106');
        $this->actingAs($user, 'web');
        $user->update(['is_active' => false]);

        $this->getJson('/api/me')->assertStatus(401);
        $this->assertGuest('web');
    }
}
