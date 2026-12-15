<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_vacation_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->onDelete('cascade');
            $table->unsignedSmallInteger('period_year');
            $table->decimal('assigned_hours', 6, 2)->default(80.00); // 10 días x 8h
            $table->decimal('adjustment_hours', 6, 2)->default(0.00);
            $table->decimal('used_hours', 6, 2)->default(0.00);
            $table->decimal('available_hours', 6, 2)->default(80.00);
            $table->decimal('daily_hours_reference', 5, 2)->default(8.00);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'period_year'], 'emp_vacation_balance_period_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_vacation_balances');
    }
};
