<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * DEVELOPMENT / TESTING ONLY: demo logins for the Operations and Printing roles (password Password@123).
 *
 *   ops.<vertical>@adinn.com   Operations executive, one per vertical (outdoor, roadshow, fixtures, signage,
 *                              pop_offsets, events_activations, media) - assigned to that vertical only
 *   ops.head@adinn.com         Operations Head
 *   printing.manager@adinn.com Printing Manager
 *   printer1..3@adinn.com      Printers
 *
 * Idempotent (updateOrCreate by email). Run: php artisan db:seed --class=OperationsPrintingUsersSeeder
 */
class OperationsPrintingUsersSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('OperationsPrintingUsersSeeder is for development/testing only.');
        }

        $n = 0;
        foreach (User::OPERATION_VERTICALS as $key => $label) {
            $n++;
            $this->user("ops.{$key}@adinn.com", "{$label} Operations", "ops.{$key}", sprintf('EMP-OPS-%03d', $n), 'operations', ['operation_verticals' => [$key]]);
        }

        $this->user('ops.head@adinn.com', 'Operations Head', 'ops.head', 'EMP-OPSH-001', 'operations_head');
        $this->user('printing.manager@adinn.com', 'Printing Manager', 'printing.manager', 'EMP-PRM-001', 'printing_manager');

        foreach (['Ravi', 'Suresh', 'Karthik'] as $i => $name) {
            $this->user('printer'.($i + 1).'@adinn.com', "{$name} Printer", 'printer'.($i + 1), sprintf('EMP-PRN-%03d', $i + 1), 'printer');
        }

        $this->command?->info('Operations / Printing demo users ready (password Password@123).');
    }

    private function user(string $email, string $name, string $username, string $code, string $role, array $extra = []): void
    {
        User::updateOrCreate(['email' => $email], [
            'name' => $name,
            'username' => $username,
            'employee_code' => $code,
            'password' => Hash::make('Password@123'),
            'role' => $role,
            'is_active' => true,
        ] + $extra);
    }
}
