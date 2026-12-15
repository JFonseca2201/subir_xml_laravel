<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->onDelete('cascade');
            $table->unsignedTinyInteger('day_of_week'); // 1 = Lunes ... 7 = Domingo
            $table->boolean('is_working_day')->default(true);
            $table->decimal('expected_hours', 5, 2)->default(8.00);
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->unsignedSmallInteger('lunch_minutes')->default(60);
            $table->unsignedSmallInteger('late_tolerance_minutes')->default(10);
            $table->timestamps();

            $table->unique(['employee_id', 'day_of_week'], 'work_schedules_emp_day_unique');
        });

        // Jornada general inicial por defecto (employee_id = null)
        $now = now();
        $defaults = [
            // Lunes a Viernes: 08:00 - 17:00, 60 min almuerzo => 8.00h
            ['employee_id' => null, 'day_of_week' => 1, 'is_working_day' => true, 'expected_hours' => 8.00, 'start_time' => '08:00:00', 'end_time' => '17:00:00', 'lunch_minutes' => 60, 'late_tolerance_minutes' => 10, 'created_at' => $now, 'updated_at' => $now],
            ['employee_id' => null, 'day_of_week' => 2, 'is_working_day' => true, 'expected_hours' => 8.00, 'start_time' => '08:00:00', 'end_time' => '17:00:00', 'lunch_minutes' => 60, 'late_tolerance_minutes' => 10, 'created_at' => $now, 'updated_at' => $now],
            ['employee_id' => null, 'day_of_week' => 3, 'is_working_day' => true, 'expected_hours' => 8.00, 'start_time' => '08:00:00', 'end_time' => '17:00:00', 'lunch_minutes' => 60, 'late_tolerance_minutes' => 10, 'created_at' => $now, 'updated_at' => $now],
            ['employee_id' => null, 'day_of_week' => 4, 'is_working_day' => true, 'expected_hours' => 8.00, 'start_time' => '08:00:00', 'end_time' => '17:00:00', 'lunch_minutes' => 60, 'late_tolerance_minutes' => 10, 'created_at' => $now, 'updated_at' => $now],
            ['employee_id' => null, 'day_of_week' => 5, 'is_working_day' => true, 'expected_hours' => 8.00, 'start_time' => '08:00:00', 'end_time' => '17:00:00', 'lunch_minutes' => 60, 'late_tolerance_minutes' => 10, 'created_at' => $now, 'updated_at' => $now],
            // Sábado: 09:00 - 16:00, 60 min almuerzo => 6.00h
            ['employee_id' => null, 'day_of_week' => 6, 'is_working_day' => true, 'expected_hours' => 6.00, 'start_time' => '09:00:00', 'end_time' => '16:00:00', 'lunch_minutes' => 60, 'late_tolerance_minutes' => 10, 'created_at' => $now, 'updated_at' => $now],
            // Domingo: no laborable => 0.00h
            ['employee_id' => null, 'day_of_week' => 7, 'is_working_day' => false, 'expected_hours' => 0.00, 'start_time' => null, 'end_time' => null, 'lunch_minutes' => 0, 'late_tolerance_minutes' => 0, 'created_at' => $now, 'updated_at' => $now],
        ];

        DB::table('work_schedules')->insert($defaults);
    }

    public function down(): void
    {
        Schema::dropIfExists('work_schedules');
    }
};
