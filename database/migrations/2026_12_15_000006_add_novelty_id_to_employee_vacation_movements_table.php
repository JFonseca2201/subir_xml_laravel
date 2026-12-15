<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_vacation_movements', function (Blueprint $table) {
            $table->foreignId('novelty_id')
                ->nullable()
                ->after('attendance_id')
                ->constrained('employee_novelties')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('employee_vacation_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('novelty_id');
        });
    }
};
