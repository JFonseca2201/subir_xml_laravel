<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->onDelete('cascade');
            $table->date('attendance_date');
            $table->time('check_in')->nullable();
            $table->time('lunch_out')->nullable();
            $table->time('lunch_in')->nullable();
            $table->time('check_out')->nullable();
            $table->decimal('expected_hours', 5, 2)->default(8.00);
            $table->decimal('worked_hours', 5, 2)->default(0.00);
            $table->decimal('vacation_hours_used', 5, 2)->default(0.00);
            $table->unsignedInteger('late_minutes')->default(0);
            $table->string('status', 30)->default('presente'); // presente, vacaciones_parciales, vacaciones_completas, falta, justificado
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['employee_id', 'attendance_date'], 'emp_attendance_date_unique');
            $table->index(['attendance_date', 'status'], 'emp_attendance_date_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_attendances');
    }
};
