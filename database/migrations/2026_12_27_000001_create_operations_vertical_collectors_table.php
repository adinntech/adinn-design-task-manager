<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * New table, additive only. The default person who collects printed jobs for a vertical (one per
 * vertical), set by the Operational Team on Collection Monitoring. A Printer Operator's collection entry
 * for a job of that vertical starts with this Employee Name and ID (still editable).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('operations_vertical_collectors')) {
            Schema::create('operations_vertical_collectors', function (Blueprint $table) {
                $table->id();
                $table->string('vertical', 40)->unique();
                $table->string('employee_id', 40);
                $table->string('employee_name', 120);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('operations_vertical_collectors');
    }
};
