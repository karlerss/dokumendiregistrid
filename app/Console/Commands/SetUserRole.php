<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SetUserRole extends Command
{
    protected $signature = 'users:role {email} {role : user, regulator, admin or none to revoke access}';

    protected $description = 'Replace the roles of a portal account';

    public function handle(): int
    {
        $user = User::where('email', Str::lower(trim($this->argument('email'))))->first();
        $role = $this->argument('role');
        if (!$user || !in_array($role, ['user', 'regulator', 'admin', 'none'], true)) {
            $this->error('Unknown account or role.');
            return self::FAILURE;
        }

        DB::transaction(fn () => $user->syncRoles($role === 'none' ? [] : [$role]));
        $this->info("Updated {$user->email}. Role: {$role}.");
        return self::SUCCESS;
    }
}
