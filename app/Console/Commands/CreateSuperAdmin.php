<?php

namespace App\Console\Commands;

use App\Services\Authorization\PlatformAdminProvisioner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class CreateSuperAdmin extends Command
{
    protected $signature = 'platform:create-super-admin
        {email : Email address of the Super Admin}
        {--name= : Display name (required for a new account)}
        {--generate-password : Generate a random password and print it once}
        {--force : Allow creating another Super Admin when one already exists}';

    protected $description = 'Create a platform Super Admin. This is the only way the first Super Admin can be created.';

    public function handle(PlatformAdminProvisioner $provisioner): int
    {
        $email = strtolower(trim((string) $this->argument('email')));

        if (Validator::make(['email' => $email], ['email' => 'required|email'])->fails()) {
            $this->error('Enter a valid email address.');

            return self::FAILURE;
        }

        if ($provisioner->superAdminExists() && ! $this->option('force')) {
            $this->error('A Super Admin already exists. Use --force to add another one.');

            return self::FAILURE;
        }

        $password = null;
        $generated = false;

        if (! \App\Models\User::query()->where('email', $email)->exists()) {
            if ($this->option('generate-password')) {
                $password = Str::password(24);
                $generated = true;
            } elseif ($this->input->isInteractive()) {
                $password = (string) $this->secret('Password (at least 12 characters, mixed case and a number)');

                if ($password !== (string) $this->secret('Confirm password')) {
                    $this->error('The passwords do not match.');

                    return self::FAILURE;
                }
            } else {
                $this->error('Run interactively, or pass --generate-password.');

                return self::FAILURE;
            }

            $errors = Validator::make(['password' => $password], ['password' => ['required', Password::min(12)->mixedCase()->numbers()]])->errors();

            if ($errors->isNotEmpty()) {
                $this->error($errors->first('password'));

                return self::FAILURE;
            }
        }

        $name = (string) ($this->option('name') ?: Str::before($email, '@'));
        $user = $provisioner->provision($email, $name, $password);

        $this->info("Super Admin ready: {$user->email}");

        if ($generated) {
            $this->warn("Generated password (shown once, change it after signing in): {$password}");
        }

        return self::SUCCESS;
    }
}
