<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('invoice_items', 'is_for_colleague')) {
            Schema::table('invoice_items', function (Blueprint $table) {
                $table->boolean('is_for_colleague')->default(false)->after('usage_type');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoice_items', 'is_for_colleague')) {
            Schema::table('invoice_items', function (Blueprint $table) {
                $table->dropColumn('is_for_colleague');
            });
        }
    }
};
