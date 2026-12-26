<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    private const ROLES = [
        'user' => ['access-portal'],
        'regulator' => ['access-portal', 'view-compliance'],
        'admin' => ['access-portal', 'view-compliance', 'manage-portal'],
    ];

    public function up(): void
    {
        foreach (self::ROLES['admin'] as $ability) {
            Permission::findOrCreate($ability, 'web');
        }

        foreach (self::ROLES as $role => $abilities) {
            Role::findOrCreate($role, 'web')->syncPermissions($abilities);
        }
    }

    public function down(): void
    {
        Role::where('guard_name', 'web')->whereIn('name', array_keys(self::ROLES))->get()->each->delete();
        Permission::where('guard_name', 'web')->whereIn('name', self::ROLES['admin'])->get()->each->delete();
    }
};
