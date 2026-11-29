<?php

namespace Tests\Feature\Database;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentFee;
use App\Models\Bill;
use App\Models\Consultation;
use App\Models\ConsultationSegment;
use App\Models\Department;
use App\Models\Drug;
use App\Models\DrugStockMovement;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\LabTest;
use App\Models\Patient;
use App\Models\PatientCoverage;
use App\Models\PatientTag;
use App\Models\Payment;
use App\Models\Practitioner;
use App\Models\Prescription;
use App\Models\TagAssignment;
use App\Models\User;
use App\Models\Visit;
use App\Models\VitalSign;
use App\Services\Settings;
use Carbon\CarbonImmutable;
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
            ->holdingCapacity()
            ->selectRaw('practitioner_id, start_at, count(*) as total')
            ->groupBy('practitioner_id', 'start_at')
            ->havingRaw('count(*) > 1')
            ->count();

        $this->assertSame(0, $duplicates);
        $this->assertSame(0, Appointment::query()->doesntHave('statusChanges')->count());
        $completed = Appointment::query()->where('status', AppointmentStatus::Completed)->first();
        $this->assertSame(['booked', 'checked_in', 'started', 'completed'], array_values(array_diff($completed->statusChanges->pluck('event')->map->value->all(), ['approved'])));
    }

    public function test_seeds_tags_with_patients_currently_wearing_them(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(200, PatientTag::count());
        $this->assertSame(30, PatientTag::query()->whereNotNull('rfid_uid')->count());
        $this->assertSame(12, Visit::query()->active()->whereHas('activeTagAssignments')->count());
        $this->assertSame(12, PatientTag::query()->where('status', 'assigned')->count());
        $this->assertSame(2, PatientTag::query()->where('status', 'lost')->count());
        $this->assertSame(0, TagAssignment::query()->active()->whereHas('visit', fn ($query) => $query->where('status', 'checked_out'))->count());
    }

    public function test_every_deploy_can_reseed_without_duplicates(): void
    {
        $this->seed(DatabaseSeeder::class);
        $counts = fn () => [
            User::withTrashed()->count(), Patient::count(), Department::count(), Practitioner::count(),
            Appointment::count(), AppointmentFee::count(), PatientTag::count(), Visit::count(),
            PatientCoverage::count(), VitalSign::count(), Consultation::count(), ConsultationSegment::count(), LabOrder::count(), LabTest::count(), LabResult::count(),
            Drug::count(), Prescription::count(), Bill::count(), Payment::count(), DrugStockMovement::count(),
        ];
        $before = $counts();

        $this->seed(DatabaseSeeder::class);

        $this->assertSame($before, $counts());
    }

    public function test_seeds_registration_queue_coverage_and_duplicates(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00'));
        $this->seed(DatabaseSeeder::class);

        $this->assertGreaterThan(50, PatientCoverage::count());
        $queue = Appointment::query()->whereDate('start_at', '>=', '2026-11-30')
            ->whereHas('patient', fn ($query) => $query->where('registration_status', 'provisional'))->count();
        $this->assertGreaterThanOrEqual(15, $queue);

        $this->actingAsRole('receptionist');
        $duplicate = Patient::query()->where('registration_status', 'provisional')->get()
            ->first(fn (Patient $candidate) => Patient::query()->where('registration_status', 'registered')
                ->where('phone', $candidate->phone)->whereDate('date_of_birth', $candidate->date_of_birth)->exists());
        $this->assertNotNull($duplicate);
        $reasons = $this->postJson('/api/v1/registration/search', ['patient_id' => $duplicate->ulid])->assertOk()->json('data.0.reasons');
        $this->assertContains('Same phone number and date of birth', $reasons);
    }

    public function test_seeds_triage_queue_and_doctor_queue(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertGreaterThan(0, VitalSign::count());
        $this->assertGreaterThan(0, Visit::query()->active()->where('triage_status', 'pending')->count());
        $this->assertGreaterThan(0, Visit::query()->active()->where('triage_status', 'done')->count());
        $this->assertGreaterThanOrEqual(4, Appointment::query()->where('status', 'checked_in')->whereDate('start_at', today())->count());
    }

    public function test_seeds_consultations_and_a_live_session_for_the_demo_doctor(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(5, Consultation::query()->where('status', 'signed')->count());
        $this->assertSame(1, Consultation::query()->where('status', 'draft_ready')->count());

        $this->actingAs(User::query()->where('email', 'doctor@gurunanak.test')->firstOrFail(), 'sanctum');
        $this->getJson('/api/v1/consultations/active')
            ->assertOk()
            ->assertJsonPath('data.status', 'awaiting_consent')
            ->assertJsonPath('data.context.latest_vitals.temperature_c', 38.6);
    }

    public function test_seeds_lab_catalogue_and_orders_in_every_stage(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertGreaterThanOrEqual(10, LabTest::count());
        foreach (['ordered', 'sample_collected', 'completed'] as $status) {
            $this->assertGreaterThan(0, LabOrder::query()->where('status', $status)->count(), $status);
        }
        $this->assertGreaterThan(0, LabOrderItem::query()->where('has_critical', true)->count());
    }

    public function test_lab_catalogue_is_seeded_even_when_demo_data_is_off(): void
    {
        config(['seeding.demo_data' => false]);

        $this->seed(DatabaseSeeder::class);

        $this->assertGreaterThan(0, LabTest::count());
        $this->assertSame(0, LabOrder::count());
    }

    public function test_seeds_pharmacy_queue_bills_and_dispensed_prescriptions(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(30, Drug::count());
        $this->assertGreaterThan(0, Drug::query()->lowStock()->count());
        $statuses = Prescription::query()->pluck('status')->map->value->countBy()->all();
        $this->assertSame(['pending' => 2, 'awaiting_payment' => 1, 'dispensed' => 2, 'partially_dispensed' => 1], array_merge(['pending' => 0, 'awaiting_payment' => 0, 'dispensed' => 0, 'partially_dispensed' => 0], $statuses));
        $this->assertSame(1, Bill::query()->where('status', 'settled')->count());
        $this->assertSame(1, Bill::query()->where('status', 'open')->count());
        $this->assertFalse(app(Settings::class)->get('pharmacy.billing_enabled'));
    }

    public function test_seeds_a_card_wearing_patient_ready_to_check_out_at_reception(): void
    {
        $this->seed(DatabaseSeeder::class);
        $paid = Bill::query()->where('status', 'settled')->sole()->visit;
        $card = $paid->activeTagAssignments()->sole()->tag;
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/visits/checkout/scan', ['value' => $card->code])
            ->assertOk()
            ->assertJsonPath('data.can_checkout', true)
            ->assertJsonPath('data.checklist.bill.status', 'settled')
            ->assertJsonPath('data.checklist.open_prescriptions', []);
    }
}
