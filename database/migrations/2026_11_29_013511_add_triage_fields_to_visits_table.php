<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Nurse triage outcome for the visit: priority decides the doctor's queue order.
     */
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->string('triage_status', 12)->default('pending')->index()->after('status');
            $table->string('triage_priority', 12)->nullable()->after('triage_status');
            $table->string('suggested_priority', 12)->nullable()->after('triage_priority');
            $table->string('triage_override_reason', 500)->nullable()->after('suggested_priority');
            $table->string('chief_complaint', 500)->nullable()->after('triage_override_reason');
            $table->foreignId('triaged_by')->nullable()->after('chief_complaint')->constrained('users')->nullOnDelete();
            $table->timestamp('triaged_at')->nullable()->after('triaged_by');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dropConstrainedForeignId('triaged_by');
            $table->dropIndex(['triage_status']);
            $table->dropColumn(['triage_status', 'triage_priority', 'suggested_priority', 'triage_override_reason', 'chief_complaint', 'triaged_at']);
        });
    }
};
