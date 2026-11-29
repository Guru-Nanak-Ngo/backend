<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One line per drug. drug_id is null for a drug the hospital does not stock.
     */
    public function up(): void
    {
        Schema::create('prescription_items', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('prescription_id')->constrained()->cascadeOnDelete();
            $table->foreignId('drug_id')->nullable()->constrained()->nullOnDelete();
            $table->string('drug_name', 200);
            $table->string('dose', 50)->nullable();
            $table->decimal('dose_units', 8, 2)->default(1);
            $table->string('route', 30)->nullable();
            $table->string('frequency', 30)->nullable();
            $table->unsignedSmallInteger('duration_days')->nullable();
            $table->unsignedInteger('quantity');
            $table->string('instructions', 500)->nullable();
            $table->string('status', 20);
            $table->foreignId('substituted_drug_id')->nullable()->constrained('drugs')->nullOnDelete();
            $table->unsignedInteger('charged_quantity')->nullable();
            $table->decimal('unit_price', 10, 2)->nullable();
            $table->unsignedInteger('quantity_dispensed')->nullable();
            $table->string('pharmacist_note', 500)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('prescription_items');
    }
};
