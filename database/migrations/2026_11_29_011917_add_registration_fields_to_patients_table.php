<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * KYC + registration status. Bookings create "provisional" patients that
     * reception registers (existing match, SHA lookup or manual KYC) on arrival.
     */
    public function up(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->dropIndex(['national_id']);
        });

        Schema::table('patients', function (Blueprint $table) {
            $table->renameColumn('national_id', 'identification_number');
        });

        Schema::table('patients', function (Blueprint $table) {
            $table->string('identification_type', 20)->nullable()->after('email');
            $table->string('nationality', 2)->default('KE')->after('identification_number');
            $table->string('county', 60)->nullable()->after('address');
            $table->string('sub_county', 60)->nullable()->after('county');
            $table->string('occupation', 100)->nullable()->after('sub_county');
            $table->string('marital_status', 20)->nullable()->after('occupation');
            $table->string('registration_status', 20)->default('provisional')->index()->after('source');
            $table->timestamp('registered_at')->nullable()->after('registration_status');
            $table->foreignId('registered_by_user_id')->nullable()->after('registered_at')->constrained('users')->nullOnDelete();
            $table->foreignId('merged_into_id')->nullable()->after('registered_by_user_id')->constrained('patients')->nullOnDelete();

            $table->index(['identification_type', 'identification_number']);
        });

        DB::table('patients')->whereNotNull('identification_number')->update(['identification_type' => 'national_id']);
        DB::table('patients')->where('source', '!=', 'public')->update([
            'registration_status' => 'registered',
            'registered_at' => DB::raw('created_at'),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->dropIndex(['identification_type', 'identification_number']);
            $table->dropConstrainedForeignId('merged_into_id');
            $table->dropConstrainedForeignId('registered_by_user_id');
            $table->dropIndex(['registration_status']);
            $table->dropColumn(['identification_type', 'nationality', 'county', 'sub_county', 'occupation', 'marital_status', 'registration_status', 'registered_at']);
        });

        Schema::table('patients', function (Blueprint $table) {
            $table->renameColumn('identification_number', 'national_id');
        });

        Schema::table('patients', function (Blueprint $table) {
            $table->index('national_id');
        });
    }
};
