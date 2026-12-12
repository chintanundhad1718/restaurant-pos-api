<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Sets the password and/or PIN of a staff member. Values are typed in hidden input,
 * so they never appear in the terminal history, code or logs.
 */
class SetStaffCredentials extends Command
{
    protected $signature = 'pos:staff-credentials {staff? : Staff code (for example stf_101) or email}';

    protected $description = 'Set the login password and/or PIN of a staff member';

    public function handle(): int
    {
        $key = $this->argument('staff') ?? $this->ask('Staff code or email');
        $user = User::where('staff_code', $key)->orWhere('email', $key)->first();

        if (! $user) {
            $this->error("No staff member found for \"{$key}\".");

            return self::FAILURE;
        }

        $this->info("Setting login details for {$user->name} ({$user->role->label()}). Leave a field empty to keep it.");

        $password = (string) $this->secret('New password (at least 8 characters)');
        if ($password !== '') {
            if (strlen($password) < 8) {
                $this->error('Password must be at least 8 characters. Nothing was changed.');

                return self::FAILURE;
            }
            $user->password = $password;
        }

        $pin = (string) $this->secret('New PIN (4 to 6 digits)');
        if ($pin !== '') {
            if (! preg_match('/^\d{4,6}$/', $pin)) {
                $this->error('PIN must be 4 to 6 digits. Nothing was changed.');

                return self::FAILURE;
            }
            $user->pin = $pin;
        }

        if (! $user->isDirty(['password', 'pin'])) {
            $this->warn('Nothing to change.');

            return self::SUCCESS;
        }

        // New details also clear a PIN lockout.
        $user->failed_pin_attempts = 0;
        $user->locked_until = null;
        $user->save();

        $this->info('Saved.');

        return self::SUCCESS;
    }
}
