<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('printing_machines', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('model_name', 80);
            $table->string('serial_number', 80)->index();
            $table->json('media_types');
            $table->decimal('sq_ft_per_hour', 8, 2)->nullable(); // null = not set yet
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('printing_machines');
    }
};
