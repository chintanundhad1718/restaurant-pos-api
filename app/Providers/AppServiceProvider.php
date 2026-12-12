<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Password reset emails link to the frontend page, not to the API.
        ResetPassword::createUrlUsing(function (User $user, string $token) {
            $frontend = rtrim(explode(',', (string) config('app.frontend_url'))[0], '/');

            return $frontend.'/reset-password?'.http_build_query(['token' => $token, 'email' => $user->email]);
        });

        ResetPassword::toMailUsing(function (User $user, string $token) {
            $minutes = config('auth.passwords.users.expire');

            return (new MailMessage)
                ->subject('Reset your Restaurant POS password')
                ->greeting("Hello {$user->name},")
                ->line('We got a request to reset the password of your Restaurant POS account.')
                ->action('Set a new password', call_user_func(ResetPassword::$createUrlCallback, $user, $token))
                ->line("This link works once and expires in {$minutes} minutes.")
                ->line('If you did not ask for this, you can ignore this email. Your password stays the same.');
        });
    }
}
