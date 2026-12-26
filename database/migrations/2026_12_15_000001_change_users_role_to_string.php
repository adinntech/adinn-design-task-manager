<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * users.role was an ENUM('admin','designer','bd','designer_head'), which rejects the new
 * operations / printing_manager / printer / store_manager roles. Roles are validated in
 * the app (User::ROLES), so the column becomes a plain string. Existing values are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE users MODIFY role VARCHAR(50) NOT NULL DEFAULT 'designer'");
        }
    }

    public function down(): void
    {
        // Intentionally not reverted: narrowing back to the old ENUM would fail once new-role users exist.
    }
};
