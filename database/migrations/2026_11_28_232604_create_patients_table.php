<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The hospital's patient registry. A patient may (optionally) have a portal/app user account.
     */
    public function up(): void
    {
        Schema::create('patients', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('patient_no', 20)->nullable()->unique();
            $table->string('first_name', 80);
            $table->string('last_name', 80);
            $table->string('other_names', 120)->nullable();
            $table->string('gender', 10)->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('phone', 15)->index();
            $table->string('email')->nullable()->index();
            $table->string('national_id', 30)->nullable()->index();
            $table->string('address', 500)->nullable();
            $table->string('next_of_kin_name', 150)->nullable();
            $table->string('next_of_kin_phone', 15)->nullable();
            $table->string('next_of_kin_relationship', 50)->nullable();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('source', 20)->default('staff');
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['last_name', 'first_name']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('patients');
    }
};
