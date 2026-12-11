<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('vehicle_equivalences', function (Blueprint $table) {
            $table->id();
            $table->string('category', 150)->nullable()->index();
            $table->string('source_model', 255)->index();
            $table->string('compatible_model', 255)->index();
            $table->string('position', 150)->nullable();
            $table->string('reference_codes', 255)->nullable();
            $table->string('fit_type', 150)->default('Calce Directo')->index();
            $table->text('technical_detail')->nullable();
            $table->string('source_certainty', 255)->nullable();
            $table->boolean('is_bidirectional')->default(true);
            $table->string('unique_hash', 64)->unique();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('vehicle_equivalences');
    }
};
