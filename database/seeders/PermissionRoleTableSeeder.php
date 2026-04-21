<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class PermissionRoleTableSeeder extends Seeder
{
    /**
     * Auto generated seed file.
     *
     * @return void
     */
    public function run()
    {
        // Assigner toutes les permissions au rôle admin (si existe)
        $adminRole = Role::where('name', 'admin')->first();
        if ($adminRole) {
            $permissions = Permission::all();
            $adminRole->permissions()->sync($permissions->pluck('id')->all());
        }

        // Assigner des permissions spécifiques au rôle user (si existe)
        $userRole = Role::where('name', 'user')->first();
        if ($userRole) {
            $userPermissions = Permission::whereIn('name', [
                'browse_admin_read',
            ])->get();
            $userRole->permissions()->sync($userPermissions->pluck('id')->all());
        }
    }
}
