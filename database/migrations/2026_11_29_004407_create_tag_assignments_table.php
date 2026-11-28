<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who wore which tag, when (history; released_at null = currently paired).
     */
    public function up(): void
    {
        Schema::create('tag_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_tag_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('visit_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at');
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->string('release_reason', 20)->nullable();
            $table->string('release_note', 500)->nullable();
            $table->timestamps();

            $table->index(['patient_id', 'released_at']);
            $table->index(['visit_id', 'released_at']);
            $table->index(['patient_tag_id', 'released_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tag_assignments');
    }
};
