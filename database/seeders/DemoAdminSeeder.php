<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * DEVELOPMENT / TESTING ONLY: one demo admin with the same demo password as the logins of DatabaseSeeder.
 * It is a class of its own, and refuses to run outside the local environment, so that a server never gets an
 * admin with a known password. An existing account is left as it is.
 *   php artisan db:seed --class=DemoAdminSeeder
 */
class DemoAdminSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('DemoAdminSeeder is for local development only.');
        }

        $admin = User::firstOrCreate(['email' => 'demo.admin@adinn.com'], [
            'name' => 'Demo Admin',
            'username' => 'demo.admin',
            'employee_code' => 'EMP-ADM-001',
            'password' => Hash::make('Password@123'),
            'role' => 'admin',
            'role_name' => 'Admin',
            'is_active' => true,
        ]);

        $this->command?->info($admin->wasRecentlyCreated ? 'Demo admin created.' : 'Demo admin already exists, nothing changed.');
    }
}
