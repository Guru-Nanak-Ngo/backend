<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reusable identification tags (wristbands / cards): a printed QR code and optional RFID chip.
     */
    public function up(): void
    {
        Schema::create('patient_tags', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('code', 30)->nullable()->unique();
            $table->string('rfid_uid', 40)->nullable()->unique();
            $table->string('label', 100)->nullable()->index();
            $table->string('status', 12)->index();
            $table->unsignedBigInteger('current_assignment_id')->nullable()->index();
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('lost_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('patient_tags');
    }
};
