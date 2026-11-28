<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Appointments are never deleted: they are cancelled, rejected or expire.
     */
    public function up(): void
    {
        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('reference', 12)->unique();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->foreignId('practitioner_id')->constrained()->restrictOnDelete();
            $table->dateTime('start_at');
            $table->dateTime('end_at');
            $table->string('visit_type', 20)->default('new');
            $table->string('reason', 1000)->nullable();
            $table->text('staff_notes')->nullable();
            $table->string('channel', 20);
            $table->string('status', 20);
            $table->foreignId('booked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancellation_reason', 500)->nullable();
            $table->timestamp('checked_in_at')->nullable();
            $table->unsignedSmallInteger('queue_number')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('no_show_at')->nullable();
            $table->unsignedTinyInteger('reschedule_count')->default(0);
            $table->decimal('fee_amount', 10, 2)->default(0);
            $table->string('currency', 3)->default('KES');
            $table->string('payment_status', 20)->default('not_required');
            $table->timestamp('payment_due_at')->nullable();
            $table->timestamps();

            $table->index(['practitioner_id', 'start_at']);
            $table->index(['status', 'start_at']);
            $table->index(['department_id', 'start_at']);
            $table->index(['patient_id', 'start_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('appointments');
    }
};
