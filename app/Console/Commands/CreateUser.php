<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class CreateUser extends Command
{
    protected $signature = 'users:create {email} {--name=} {--role=user}';

    protected $description = 'Create a portal account with a password entered at the prompt';

    public function handle(): int
    {
        $email = Str::lower(trim($this->argument('email')));
        $role = $this->option('role');
        $name = $this->option('name') ?? $email;
        $validator = validator(compact('email', 'role', 'name'), [
            'email' => 'required|email|max:255|unique:users',
            'name' => 'required|string|max:255',
            'role' => 'required|in:user,regulator,admin',
        ]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());
            return self::FAILURE;
        }

        $password = $this->secret('Password');
        $validator = validator([
            'password' => $password,
            'password_confirmation' => $this->secret('Confirm password'),
        ], ['password' => ['required', 'confirmed', 'max:72', Password::min(12)]]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());
            return self::FAILURE;
        }

        DB::transaction(function () use ($name, $email, $password, $role) {
            User::create(compact('name', 'email', 'password'))->assignRole($role);
        });

        $this->info("Created {$email} with role {$role}.");
        return self::SUCCESS;
    }
}
