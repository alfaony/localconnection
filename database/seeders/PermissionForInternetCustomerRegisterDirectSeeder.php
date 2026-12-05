<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\PermissionRole;
use App\Models\Role;
use App\Schemas\RoleSchema;
use Illuminate\Database\Seeder;

/**
 * Permission untuk fitur "Registrasi Langsung" pelanggan internet oleh admin
 * (administrasi + PPPoE dibuat sekaligus, tanpa approval).
 *
 * Route : internet-customer.register_direct  → method `register_direct`
 * Table : internet_customers
 *
 * Default hanya untuk Super Admin, Root & Administrator. Role lain bisa
 * diberikan manual lewat menu Role.
 *
 * php artisan db:seed --class=PermissionForInternetCustomerRegisterDirectSeeder
 */
class PermissionForInternetCustomerRegisterDirectSeeder extends Seeder
{
    public function run()
    {
        $permission = Permission::firstOrCreate(
            [
                'table'  => 'internet_customers',
                'method' => 'register_direct',
            ],
            [
                'name'       => 'Register_direct Internet Customer',
                'model'      => 'InternetCustomer',
                'guard_name' => 'web',
            ]
        );

        $roles = Role::whereIn('name', [
            RoleSchema::SUPER_ADMIN,
            RoleSchema::ROOT,
            RoleSchema::ADMIN,
        ])->get();

        if ($roles->isEmpty()) {
            $this->command->warn('Role Super Admin / Root / Administrator tidak ditemukan.');
        }

        foreach ($roles as $role) {
            PermissionRole::firstOrCreate([
                'role_id'       => $role->id,
                'permission_id' => $permission->id,
            ]);
        }

        $this->command->info("Permission register_direct Internet Customer diberikan ke {$roles->count()} role.");

        $this->call(ClearPermissionSeeder::class);
    }
}
