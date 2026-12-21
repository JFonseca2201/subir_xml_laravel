<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            if (!Schema::hasColumn('sales', 'email_sent_at')) {
                $table->timestamp('email_sent_at')->nullable()->after('pdf_path');
            }
            if (!Schema::hasColumn('sales', 'email_sent_to')) {
                $table->string('email_sent_to', 255)->nullable()->after('email_sent_at');
            }
            if (!Schema::hasColumn('sales', 'email_send_status')) {
                $table->string('email_send_status', 20)->nullable()->after('email_sent_to');
            }
            if (!Schema::hasColumn('sales', 'email_send_error')) {
                $table->text('email_send_error')->nullable()->after('email_send_status');
            }
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $cols = array_filter(
                ['email_sent_at', 'email_sent_to', 'email_send_status', 'email_send_error'],
                fn ($c) => Schema::hasColumn('sales', $c)
            );
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
