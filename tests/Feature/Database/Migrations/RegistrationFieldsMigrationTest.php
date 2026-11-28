<?php

namespace Tests\Feature\Database\Migrations;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class RegistrationFieldsMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_backfills_identification_and_registration_status_for_existing_rows(): void
    {
        $this->artisan('migrate:rollback', ['--step' => 2, '--path' => [
            'database/migrations/2026_11_29_011917_add_registration_fields_to_patients_table.php',
            'database/migrations/2026_11_29_011919_create_patient_coverages_table.php',
        ]])->assertSuccessful();

        $row = fn (string $source, ?string $nationalId) => [
            'ulid' => strtolower((string) Str::ulid()), 'first_name' => 'A', 'last_name' => 'B', 'phone' => '254712345678',
            'national_id' => $nationalId, 'source' => $source, 'created_at' => now(), 'updated_at' => now(),
        ];
        DB::table('patients')->insert([$row('public', null), $row('staff', '12345678')]);

        $this->artisan('migrate')->assertSuccessful();

        $public = DB::table('patients')->where('source', 'public')->first();
        $staff = DB::table('patients')->where('source', 'staff')->first();
        $this->assertSame('provisional', $public->registration_status);
        $this->assertNull($public->identification_type);
        $this->assertSame('registered', $staff->registration_status);
        $this->assertSame('national_id', $staff->identification_type);
        $this->assertSame('12345678', $staff->identification_number);
        $this->assertNotNull($staff->registered_at);
    }
}
