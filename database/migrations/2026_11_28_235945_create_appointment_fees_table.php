<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pricing rules. The most specific active rule wins; see App\Services\FeeResolver.
     */
    public function up(): void
    {
        Schema::create('appointment_fees', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('label', 100);
            $table->foreignId('department_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('practitioner_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('visit_type', 20)->nullable();
            $table->decimal('amount', 10, 2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('appointment_fees');
    }
};
