<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class MakeUser extends Command
{
    protected $signature = 'pharos:user
        {email : The address the person signs in with}
        {--name=Admin : The name shown in the admin}
        {--password= : At least 12 characters; leave out to get a random one printed once. Visible to others on this server while the command runs}
        {--role= : admin or user; a new account is an admin, an existing one keeps its role}';

    protected $description = 'Create or update an admin user';

    public function handle(): int
    {
        $role = $this->option('role');

        if ($role !== null && UserRole::tryFrom($role) === null) {
            $this->error('Unknown role. Use admin or user.');

            return self::FAILURE;
        }

        // The installer's rule, also for the way in that skips the installer.
        $given = $this->option('password');
        if ($given !== null && $given !== '') {
            $validator = Validator::make(['password' => $given], ['password' => [Password::min(12)]]);
            if ($validator->fails()) {
                $this->error($validator->errors()->first('password'));

                return self::FAILURE;
            }
        }

        $password = $given ?: Str::random(16);
        $email = $this->argument('email');

        // The way back in when the last administrator was demoted or lost: a new
        // account is an admin unless --role says otherwise; an existing one keeps its role.
        $attributes = ['name' => $this->option('name'), 'password' => Hash::make($password)];
        if ($role !== null) {
            $attributes['role'] = UserRole::from($role);
        } elseif (! User::where('email', $email)->exists()) {
            $attributes['role'] = UserRole::Admin;
        }

        $user = User::updateOrCreate(['email' => $email], $attributes);

        $this->info("User {$user->email} ready as {$user->role->label()}.");

        if (! $given) {
            $this->line('');
            $this->line("  password: {$password}");
            $this->line('');
            $this->warn('Shown once. It is stored hashed.');
        }

        return self::SUCCESS;
    }
}
