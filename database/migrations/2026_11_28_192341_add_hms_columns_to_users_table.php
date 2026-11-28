<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->ulid('ulid')->unique()->after('id');
            $table->string('phone', 30)->nullable()->after('email');
            $table->string('employee_no', 50)->nullable()->unique()->after('phone');
            $table->string('status', 20)->default('active')->index()->after('password');
            $table->timestamp('last_login_at')->nullable()->after('status');
            $table->string('last_login_ip', 45)->nullable()->after('last_login_at');
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropUnique(['ulid']);
            $table->dropUnique(['employee_no']);
            $table->dropIndex(['status']);
            $table->dropColumn(['ulid', 'phone', 'employee_no', 'status', 'last_login_at', 'last_login_ip']);
        });
    }
};
