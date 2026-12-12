<?php

namespace App\Console\Commands;

use App\Enums\StaffRole;
use App\Models\Branch;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Creates the owner account of a new restaurant, for the first login on a server.
 * The password and PIN are typed in hidden input, so they never appear in the
 * terminal history, code or logs. The owner then adds other staff on the Staff screen.
 */
class CreateOwner extends Command
{
    protected $signature = 'pos:create-owner
        {--name= : Full name}
        {--email= : Login email}
        {--phone= : 10-digit mobile number (optional)}
        {--branch= : Branch code, for example BLR-KOR (asked when there is more than one)}';

    protected $description = 'Create an owner account with a password and PIN';

    public function handle(): int
    {
        $branches = Branch::orderBy('id')->get();
        if ($branches->isEmpty()) {
            $this->error('No branch found. Create one first, for example: php artisan db:seed --class=BranchSeeder');

            return self::FAILURE;
        }

        $branch = $this->pickBranch($branches);
        if ($branch === null) {
            return self::FAILURE;
        }

        $name = trim((string) ($this->option('name') ?? $this->ask('Full name')));
        $email = Str::lower(trim((string) ($this->option('email') ?? $this->ask('Login email'))));
        $phone = trim((string) ($this->option('phone') ?? $this->ask('Mobile number (optional, press Enter to skip)', '')));

        $details = Validator::make(
            ['name' => $name, 'email' => $email, 'phone' => $phone],
            [
                'name' => ['required', 'string', 'min:2', 'max:80'],
                'email' => ['required', 'email:rfc', 'max:120', 'unique:users,email'],
                'phone' => ['nullable', 'string', Phone::mobileRule()],
            ],
            [
                'name.required' => 'Enter the full name.',
                'name.min' => 'Enter the full name.',
                'email.required' => 'Enter the login email.',
                'email.email' => 'Enter a valid email address.',
                'email.unique' => 'Another staff member already uses this email.',
            ],
        );
        if ($details->fails()) {
            return $this->failWith($details->errors()->all());
        }

        $phone = $phone === '' ? null : Phone::mobile($phone);
        if ($phone !== null && User::where('phone', $phone)->exists()) {
            return $this->failWith(['Another staff member already uses this mobile number.']);
        }

        $password = (string) $this->secret('Password (at least 8 characters)');
        if (strlen($password) < 8) {
            return $this->failWith(['Password must be at least 8 characters.']);
        }
        if ((string) $this->secret('Type the password again') !== $password) {
            return $this->failWith(['The two passwords are not the same.']);
        }

        $pin = (string) $this->secret('PIN for switching user, 4 to 6 digits (optional, press Enter to skip)');
        if ($pin !== '' && ! preg_match('/^\d{4,6}$/', $pin)) {
            return $this->failWith(['PIN must be 4 to 6 digits.']);
        }

        $owner = new User([
            'staff_code' => $this->newStaffCode(),
            'branch_id' => $branch->id,
            'name' => $name,
            'email' => $email,
            'role' => StaffRole::Owner,
            'phone' => $phone,
            'is_active' => true,
            'joined_on' => Carbon::now(config('pos.timezone'))->toDateString(),
        ]);
        $owner->password = $password;
        $owner->pin = $pin === '' ? null : $pin;
        $owner->save();

        $this->info("Owner created: {$owner->name} <{$owner->email}>, staff code {$owner->staff_code}, branch {$branch->code}.");
        $this->line('They can now log in. Add other staff on the Staff screen, then set their logins with: php artisan pos:staff-credentials <email>');

        return self::SUCCESS;
    }

    /** The --branch option, the only branch, or a choice from the list. Null when the code is unknown. */
    private function pickBranch(Collection $branches): ?Branch
    {
        $code = $this->option('branch');
        if ($code !== null) {
            $branch = $branches->first(fn (Branch $b) => strcasecmp($b->code, (string) $code) === 0);
            if ($branch === null) {
                $this->error("No branch with code \"{$code}\". Codes: ".$branches->pluck('code')->implode(', '));
            }

            return $branch;
        }

        if ($branches->count() === 1) {
            return $branches->first();
        }

        $choice = $this->choice('Home branch', $branches->map(fn (Branch $b) => "{$b->code} ({$b->name})")->all(), 0);

        return $branches->first(fn (Branch $b) => str_starts_with($choice, $b->code.' '));
    }

    /** Same format as staff ids made by the frontend, for example stf_k3j9x2m1qa. */
    private function newStaffCode(): string
    {
        do {
            $code = 'stf_'.Str::lower(Str::random(10));
        } while (User::where('staff_code', $code)->exists());

        return $code;
    }

    /** Shows every problem and stops without saving anything. */
    private function failWith(array $messages): int
    {
        foreach ($messages as $message) {
            $this->error($message);
        }
        $this->line('Nothing was saved.');

        return self::FAILURE;
    }
}
