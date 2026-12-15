<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_vacation_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vacation_balance_id')->constrained('employee_vacation_balances')->onDelete('cascade');
            $table->foreignId('employee_id')->constrained('employees')->onDelete('cascade');
            $table->foreignId('attendance_id')->nullable()->constrained('employee_attendances')->nullOnDelete();
            $table->date('movement_date');
            $table->string('movement_type', 40); // asignacion_inicial, debito_permiso, debito_dia_completo, credito_ajuste, reverso
            $table->decimal('hours', 6, 2); // positivo = crédito/asignación/reverso, negativo = débito
            $table->decimal('balance_before', 6, 2);
            $table->decimal('balance_after', 6, 2);
            $table->string('reason', 255);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'movement_date'], 'emp_vac_mov_emp_date_idx');
            $table->index(['vacation_balance_id', 'created_at'], 'emp_vac_mov_bal_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_vacation_movements');
    }
};
