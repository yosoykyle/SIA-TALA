<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreateSystemAdministrator extends Command
{
    /**
     * @var string
     */
    protected $signature = 'tala:create-system-admin
        {email : Sign-in email address for the first System Administrator}
        {--first-name= : Given name}
        {--last-name= : Family name}';

    /**
     * @var string
     */
    protected $description = 'Create the first System Administrator on a new installation (server operators only)';

    public function handle(): int
    {
        if ($this->activeSystemAdministratorExists()) {
            $this->components->error('An active System Administrator already exists. Invite further staff from Staff access in the app.');

            return self::FAILURE;
        }

        $firstName = trim((string) ($this->option('first-name') ?: $this->ask('First name')));
        $lastName = trim((string) ($this->option('last-name') ?: $this->ask('Last name')));
        $password = (string) $this->secret('Password (at least 15 characters)');
        $passwordConfirmation = (string) $this->secret('Repeat the password');

        $validator = Validator::make([
            'email' => (string) $this->argument('email'),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'password' => $password,
            'password_confirmation' => $passwordConfirmation,
        ], [
            'email' => ['required', 'email:rfc', 'max:255', 'unique:users,email'],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->components->error($message);
            }

            return self::FAILURE;
        }

        $administrator = DB::transaction(function () use ($firstName, $lastName, $password): User {
            $user = new User;
            $user->forceFill([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'name' => $firstName.' '.$lastName,
                'email' => (string) $this->argument('email'),
                'password' => $password,
                'status' => User::StatusActive,
                'email_verified_at' => now(),
            ])->save();
            $user->syncRoles([User::StaffRoleSystemSuperAdmin]);

            return $user;
        });

        $this->components->info("Created System Administrator {$administrator->email}.");
        $this->line('Sign in at '.rtrim((string) config('app.url'), '/').'/admin. Two-factor setup is required on first sign-in.');

        return self::SUCCESS;
    }

    private function activeSystemAdministratorExists(): bool
    {
        return User::query()
            ->role(User::StaffRoleSystemSuperAdmin)
            ->where('status', User::StatusActive)
            ->exists();
    }
}
