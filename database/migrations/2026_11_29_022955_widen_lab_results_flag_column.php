<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * "critical_high" / "critical_low" exceed the original 10 characters.
     */
    public function up(): void
    {
        Schema::table('lab_results', function (Blueprint $table) {
            $table->string('flag', 20)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('lab_results', function (Blueprint $table) {
            $table->string('flag', 10)->change();
        });
    }
};
