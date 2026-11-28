<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Payments ledger: every M-Pesa STK attempt, cash receipt and waiver.
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('appointment_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->string('method', 10);
            $table->string('status', 12);
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('KES');
            $table->string('phone', 15)->nullable();
            $table->string('merchant_request_id', 100)->nullable();
            $table->string('checkout_request_id', 100)->nullable()->unique();
            $table->string('mpesa_receipt', 30)->nullable()->unique();
            $table->string('reference', 100)->nullable();
            $table->string('result_code', 10)->nullable();
            $table->string('result_desc', 255)->nullable();
            $table->json('raw_callback')->nullable();
            $table->string('environment', 12)->nullable();
            $table->foreignId('initiated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['appointment_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
