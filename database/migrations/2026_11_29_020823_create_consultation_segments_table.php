<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Transcript pieces in order. Audio itself is never stored.
     */
    public function up(): void
    {
        Schema::create('consultation_segments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('consultation_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('source', 10);
            $table->text('text');
            $table->unsignedInteger('duration_ms')->nullable();
            $table->decimal('confidence', 4, 3)->nullable();
            $table->timestamp('received_at');

            $table->unique(['consultation_id', 'sequence']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('consultation_segments');
    }
};
