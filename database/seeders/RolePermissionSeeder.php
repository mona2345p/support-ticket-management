<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Guard;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    private const PERMISSIONS = [
        'view-all-tickets',
        'view-department-tickets',
        'view-assigned-tickets',
        'view-own-tickets',
        'create-ticket',
        'assign-ticket',
        'view-customer',
        'manage-customer',
        'manage-department',
        'export-ticket',
        'download-attachment',
    ];

    private const ROLE_PERMISSIONS = [
        'Admin' => self::PERMISSIONS,
        'Supervisor' => [
            'view-department-tickets',
            'create-ticket',
            'assign-ticket',
            'view-customer',
            'export-ticket',
            'download-attachment',
        ],
        'Agent' => [
            'view-assigned-tickets',
            'create-ticket',
            'view-customer',
            'export-ticket',
            'download-attachment',
        ],
        'Customer' => [
            'view-own-tickets',
            'create-ticket',
            'export-ticket',
            'download-attachment',
        ],
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $guard = Guard::getDefaultName(Role::class);

        $permissions = [];

        foreach (self::PERMISSIONS as $permissionName) {
            $permissions[$permissionName] = Permission::findOrCreate($permissionName, $guard);
        }

        foreach (self::ROLE_PERMISSIONS as $roleName => $permissionNames) {
            $role = Role::findOrCreate($roleName, $guard);

            $role->syncPermissions(array_map(
                static fn (string $permissionName) => $permissions[$permissionName],
                $permissionNames
            ));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
