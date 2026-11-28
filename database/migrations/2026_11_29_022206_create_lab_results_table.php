<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Result value per parameter, with the reference range snapshotted at the time.
     */
    public function up(): void
    {
        Schema::create('lab_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_order_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lab_test_parameter_id')->constrained()->restrictOnDelete();
            $table->string('value', 500);
            $table->decimal('numeric_value', 12, 3)->nullable();
            $table->string('unit', 20)->nullable();
            $table->string('reference_range', 60)->nullable();
            $table->string('flag', 10);
            $table->timestamps();

            $table->unique(['lab_order_item_id', 'lab_test_parameter_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('lab_results');
    }
};
