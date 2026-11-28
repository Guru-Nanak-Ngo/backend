<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Observations recorded by nurses (append-only; corrections are new readings).
     */
    public function up(): void
    {
        Schema::create('vital_signs', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('visit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at');
            $table->decimal('temperature_c', 4, 1)->nullable();
            $table->unsignedSmallInteger('pulse_bpm')->nullable();
            $table->unsignedSmallInteger('respiratory_rate')->nullable();
            $table->unsignedSmallInteger('systolic_bp')->nullable();
            $table->unsignedSmallInteger('diastolic_bp')->nullable();
            $table->unsignedTinyInteger('spo2')->nullable();
            $table->boolean('on_supplemental_oxygen')->default(false);
            $table->decimal('weight_kg', 5, 2)->nullable();
            $table->decimal('height_cm', 5, 1)->nullable();
            $table->decimal('bmi', 4, 1)->nullable();
            $table->unsignedTinyInteger('pain_score')->nullable();
            $table->decimal('blood_glucose_mmol', 4, 1)->nullable();
            $table->decimal('muac_cm', 4, 1)->nullable();
            $table->string('consciousness', 20)->nullable();
            $table->string('notes', 2000)->nullable();
            $table->unsignedTinyInteger('early_warning_score')->nullable();
            $table->string('warning_level', 12)->nullable();
            $table->json('flags')->nullable();
            $table->string('suggested_priority', 12);
            $table->timestamps();

            $table->index(['visit_id', 'recorded_at']);
            $table->index(['patient_id', 'recorded_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('vital_signs');
    }
};
