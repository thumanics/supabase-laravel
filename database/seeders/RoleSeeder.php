<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

class RoleSeeder extends Seeder
{
    private const ROLES = [
        ['name' => 'admin', 'display_name' => 'Admin'],
        ['name' => 'user', 'display_name' => 'User'],
    ];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach (self::ROLES as $roleData) {
            Role::firstOrCreate(
                ['name' => $roleData['name'], 'guard_name' => 'api'],
                ['display_name' => $roleData['display_name']]
            );
        }
    }
}
