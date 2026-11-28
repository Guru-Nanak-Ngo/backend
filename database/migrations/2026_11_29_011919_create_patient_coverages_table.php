<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Health cover held by a patient (SHA today; private insurers later).
     */
    public function up(): void
    {
        Schema::create('patient_coverages', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 20);
            $table->string('member_number', 40);
            $table->string('status', 20);
            $table->string('scheme', 60)->nullable();
            $table->string('member_type', 20)->nullable();
            $table->string('source', 20);
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->unique(['patient_id', 'provider']);
            $table->index(['provider', 'member_number']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('patient_coverages');
    }
};
