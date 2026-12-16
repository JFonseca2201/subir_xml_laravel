<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_novelties', function (Blueprint $table) {
            $table->date('voucher_due_date')->nullable()->after('voucher_original_name');
            $table->timestamp('converted_to_vacation_at')->nullable()->after('voucher_due_date');
            $table->string('original_novelty_type', 40)->nullable()->after('converted_to_vacation_at');
        });
    }

    public function down(): void
    {
        Schema::table('employee_novelties', function (Blueprint $table) {
            $table->dropColumn([
                'voucher_due_date',
                'converted_to_vacation_at',
                'original_novelty_type',
            ]);
        });
    }
};
