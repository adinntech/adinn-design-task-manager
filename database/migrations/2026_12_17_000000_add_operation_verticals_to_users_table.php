<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The verticals an Operation user works on (one or more keys of User::OPERATION_VERTICALS,
 * set by Admin -> Operation Onboarding). The Operational Team module shows a user only the
 * submissions whose design_tasks.vertical is in this list.
 *
 * Additive and nullable: existing users are untouched. Kept separate from
 * experienced_verticals, which is Designer/BD profile data that the User Management
 * edit form clears for every other role.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'operation_verticals')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->json('operation_verticals')->nullable()->after('role_name');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'operation_verticals')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('operation_verticals');
            });
        }
    }
};
