<?php

namespace Tests\Feature\Database;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentFee;
use App\Models\Department;
use App\Models\Practitioner;
use App\Models\User;
use App\Services\Settings;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClinicAndAppointmentSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_seed_builds_a_bookable_hospital(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(8, Department::count());
        $this->assertSame(User::role('doctor')->where('status', 'active')->count(), Practitioner::count());
        $this->assertSame(11, Practitioner::query()->first()->schedules()->count());
        $this->assertSame(4, AppointmentFee::count());
        $this->assertFalse(app(Settings::class)->get('billing.appointment_fees_enabled'));
        $this->assertGreaterThanOrEqual(100, Appointment::count());
    }

    public function test_seeded_appointments_never_double_book_and_have_timelines(): void
    {
        $this->seed(DatabaseSeeder::class);

        $duplicates = Appointment::query()
            ->selectRaw('practitioner_id, start_at, count(*) as total')
            ->groupBy('practitioner_id', 'start_at')
            ->havingRaw('count(*) > 1')
            ->count();

        $this->assertSame(0, $duplicates);
        $this->assertSame(0, Appointment::query()->doesntHave('statusChanges')->count());
        $completed = Appointment::query()->where('status', AppointmentStatus::Completed)->first();
        $this->assertSame(['booked', 'checked_in', 'started', 'completed'], array_values(array_diff($completed->statusChanges->pluck('event')->map->value->all(), ['approved'])));
    }
}
