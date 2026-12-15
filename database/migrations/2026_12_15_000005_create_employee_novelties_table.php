<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_novelties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->onDelete('cascade');
            $table->foreignId('attendance_id')->nullable()->constrained('employee_attendances')->nullOnDelete();
            $table->foreignId('vacation_movement_id')->nullable()->constrained('employee_vacation_movements')->nullOnDelete();
            $table->date('novelty_date');
            $table->unsignedSmallInteger('period_year');
            $table->string('novelty_type', 40);
            // permiso_vacaciones_horas, vacaciones_dia_completo, enfermedad_comprobante,
            // permiso_sin_goce, calamidad_justificada, falta_injustificada, credito_ajuste_vacaciones
            $table->string('entry_mode', 20)->default('hours'); // hours, time_range, full_day
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->decimal('hours', 6, 2)->default(0.00);
            $table->boolean('deducts_vacation')->default(false);
            $table->boolean('has_voucher')->default(false);
            $table->string('voucher_reference', 150)->nullable();
            $table->string('voucher_path', 255)->nullable();
            $table->string('voucher_original_name', 255)->nullable();
            $table->string('reason', 255);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['employee_id', 'novelty_date'], 'emp_nov_emp_date_idx');
            $table->index(['period_year', 'novelty_type'], 'emp_nov_year_type_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_novelties');
    }
};
