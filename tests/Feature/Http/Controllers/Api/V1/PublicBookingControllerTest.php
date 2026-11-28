<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Department;
use App\Models\Patient;
use App\Models\Practitioner;
use App\Services\BookingManageToken;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicBookingControllerTest extends TestCase
{
    use RefreshDatabase;

    private Department $department;

    private Practitioner $practitioner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00'));
        $this->department = Department::factory()->create(['slug' => 'dental', 'name' => 'Dental Clinic']);
        $this->practitioner = Practitioner::factory()->for($this->department)->workingDays([1, 2], '08:00', '10:00')->create();
    }

    /**
     * @return array<string, mixed>
     */
    private function booking(array $overrides = []): array
    {
        return [
            'first_name' => 'Amina',
            'last_name' => 'Odhiambo',
            'date_of_birth' => '1994-07-21',
            'phone' => '0712 345 678',
            'email' => 'amina@example.com',
            'department' => 'dental',
            'start_at' => '2026-11-30T09:00:00+03:00',
            'reason' => 'Toothache',
            'consent' => true,
            ...$overrides,
        ];
    }

    private function bookAndGetToken(): array
    {
        $response = $this->postJson('/api/v1/public/appointments', $this->booking())->assertCreated();

        return [$response->json('data.appointment.reference'), $response->json('data.manage_token')];
    }

    public function test_booking_config_is_available_even_when_booking_is_closed(): void
    {
        app(Settings::class)->set('appointments', ['public_booking_enabled' => false]);
        app(Settings::class)->set('hospital', ['name' => 'Guru Nanak Hospital', 'phone' => '+254 700 000 000']);

        $this->getJson('/api/v1/public/booking-config')
            ->assertOk()
            ->assertJsonPath('data.hospital.name', 'Guru Nanak Hospital')
            ->assertJsonPath('data.booking.enabled', false)
            ->assertJsonPath('data.payments.fees_enabled', false)
            ->assertJsonPath('data.visit_types.0.value', 'new')
            ->assertJsonMissingPath('data.payments.consumer_key');
    }

    public function test_every_booking_endpoint_returns_503_when_closed(): void
    {
        app(Settings::class)->set('appointments', ['public_booking_enabled' => false]);
        app(Settings::class)->set('hospital', ['phone' => '0700000000']);

        $this->getJson('/api/v1/public/departments')
            ->assertStatus(503)
            ->assertJsonPath('message', 'Online booking is currently unavailable. Please call 0700000000.');
        $this->postJson('/api/v1/public/appointments', $this->booking())->assertStatus(503);

        $this->assertSame(0, Appointment::count());
    }

    public function test_departments_lists_only_public_departments_with_online_practitioners(): void
    {
        Department::factory()->internal()->create(['slug' => 'theatre']);
        Department::factory()->create(['slug' => 'empty-clinic']);
        Practitioner::factory()->offline()->for(Department::factory()->create(['slug' => 'offline-only']))->create();

        $this->getJson('/api/v1/public/departments')
            ->assertOk()
            ->assertExactJson([
                'success' => true, 'message' => 'OK', 'meta' => [], 'errors' => null,
                'data' => [['slug' => 'dental', 'name' => 'Dental Clinic', 'description' => $this->department->description]],
            ]);
    }

    public function test_practitioners_hide_internal_fields(): void
    {
        $this->getJson('/api/v1/public/departments/dental/practitioners')
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->practitioner->ulid)
            ->assertJsonMissingPath('data.0.user')
            ->assertJsonMissingPath('data.0.email');
    }

    public function test_availability_applies_patient_window_and_hides_doctor_names(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 07:30'));

        $this->getJson('/api/v1/public/availability?department=dental&date_from=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.days.0.slots.0.start', '2026-11-30T08:30:00+03:00')
            ->assertJsonMissingPath('data.days.0.slots.0.practitioners');
    }

    public function test_availability_range_over_14_days_returns_422(): void
    {
        $this->getJson('/api/v1/public/availability?department=dental&date_from=2026-11-30&date_to=2026-12-20')
            ->assertUnprocessable()
            ->assertJsonPath('errors.date_to.0', 'The date range may not exceed 14 days.');
    }

    public function test_guest_books_and_receives_reference_and_manage_token(): void
    {
        $response = $this->postJson('/api/v1/public/appointments', $this->booking());

        $response->assertCreated()
            ->assertJsonPath('message', 'Your appointment request has been received.')
            ->assertJsonPath('data.appointment.status.value', 'pending')
            ->assertJsonPath('data.appointment.department', 'Dental Clinic')
            ->assertJsonPath('data.appointment.patient.phone', '2547•••••678')
            ->assertJsonPath('data.appointment.can_cancel', true)
            ->assertJsonMissingPath('data.appointment.id')
            ->assertJsonMissingPath('data.appointment.staff_notes');

        $this->assertNotEmpty($response->json('data.manage_token'));
        $patient = Patient::query()->sole();
        $this->assertSame('public', $patient->source->value);
        $this->assertSame('254712345678', $patient->phone);
        $this->assertSame('public_web', Appointment::query()->sole()->channel->value);
    }

    public function test_booking_is_confirmed_immediately_when_approval_is_off(): void
    {
        app(Settings::class)->set('appointments', ['require_approval_public' => false]);

        $this->postJson('/api/v1/public/appointments', $this->booking())
            ->assertCreated()
            ->assertJsonPath('message', 'Your appointment is confirmed.')
            ->assertJsonPath('data.appointment.status.value', 'approved');
    }

    public function test_returning_patient_is_matched_instead_of_duplicated(): void
    {
        $existing = Patient::factory()->create(['first_name' => 'Amina', 'phone' => '254712345678', 'date_of_birth' => '1994-07-21', 'email' => null]);

        $this->postJson('/api/v1/public/appointments', $this->booking())->assertCreated();

        $this->assertSame(1, Patient::count());
        $this->assertSame('amina@example.com', $existing->fresh()->email);
        $this->assertSame($existing->id, Appointment::query()->sole()->patient_id);
    }

    public function test_honeypot_field_rejects_bots_with_422(): void
    {
        $this->postJson('/api/v1/public/appointments', $this->booking(['website' => 'http://spam.example']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.website.0', 'Your booking could not be processed.');

        $this->assertSame(0, Appointment::count());
    }

    public function test_consent_is_required_with_422(): void
    {
        $this->postJson('/api/v1/public/appointments', $this->booking(['consent' => false]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.consent.0', 'Please accept the terms to book an appointment.');
    }

    public function test_date_of_birth_and_kenyan_phone_are_required_with_422(): void
    {
        $this->postJson('/api/v1/public/appointments', $this->booking(['date_of_birth' => null, 'phone' => '+14155552671']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_of_birth', 'phone']);
    }

    public function test_slot_already_taken_returns_409(): void
    {
        Appointment::factory()->for($this->practitioner)->at('2026-11-30 09:00')->create();
        Practitioner::query()->whereKeyNot($this->practitioner->id)->delete();

        $this->postJson('/api/v1/public/appointments', $this->booking())
            ->assertStatus(409)
            ->assertJsonPath('message', 'This time slot is no longer available. Please choose another time.');
    }

    public function test_offline_practitioner_cannot_be_booked_publicly_422(): void
    {
        $this->practitioner->update(['accepts_online_booking' => false]);

        $this->postJson('/api/v1/public/appointments', $this->booking(['practitioner' => $this->practitioner->ulid]))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This practitioner does not accept online bookings.');
    }

    public function test_lookup_with_reference_and_phone_returns_new_token(): void
    {
        [$reference] = $this->bookAndGetToken();

        $this->postJson('/api/v1/public/appointments/lookup', ['reference' => strtolower(str_replace('-', ' ', $reference)), 'phone' => '+254712345678'])
            ->assertOk()
            ->assertJsonPath('data.appointment.reference', $reference)
            ->assertJsonStructure(['data' => ['manage_token', 'manage_token_expires_at']]);
    }

    public function test_lookup_with_wrong_phone_returns_generic_404(): void
    {
        [$reference] = $this->bookAndGetToken();

        $this->postJson('/api/v1/public/appointments/lookup', ['reference' => $reference, 'phone' => '0799999999'])
            ->assertNotFound()
            ->assertJsonPath('message', 'We could not find a booking with those details.');

        $this->postJson('/api/v1/public/appointments/lookup', ['reference' => 'APT-ZZZZZZ', 'phone' => '0712345678'])
            ->assertNotFound()
            ->assertJsonPath('message', 'We could not find a booking with those details.');
    }

    public function test_viewing_a_booking_requires_its_manage_token_401(): void
    {
        [$reference, $token] = $this->bookAndGetToken();

        $this->getJson("/api/v1/public/appointments/{$reference}")
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Your session has expired. Please look up your booking again.');

        $this->getJson("/api/v1/public/appointments/{$reference}", [BookingManageToken::HEADER => $token])
            ->assertOk()
            ->assertJsonPath('data.reference', $reference);
    }

    public function test_token_for_one_booking_cannot_open_another(): void
    {
        [, $token] = $this->bookAndGetToken();
        $other = Appointment::factory()->for($this->practitioner)->at('2026-12-01 08:00')->create();

        $this->getJson("/api/v1/public/appointments/{$other->reference}", [BookingManageToken::HEADER => $token])->assertUnauthorized();
    }

    public function test_expired_token_returns_401(): void
    {
        [$reference, $token] = $this->bookAndGetToken();
        $this->travel(31)->minutes();

        $this->getJson("/api/v1/public/appointments/{$reference}", [BookingManageToken::HEADER => $token])->assertUnauthorized();
    }

    public function test_tampered_token_returns_401(): void
    {
        [$reference] = $this->bookAndGetToken();

        $this->getJson("/api/v1/public/appointments/{$reference}", [BookingManageToken::HEADER => 'not-a-token'])->assertUnauthorized();
    }

    public function test_guest_cancels_with_token(): void
    {
        [$reference, $token] = $this->bookAndGetToken();

        $this->postJson("/api/v1/public/appointments/{$reference}/cancel", ['reason' => 'Travelling'], [BookingManageToken::HEADER => $token])
            ->assertOk()
            ->assertJsonPath('message', 'Your appointment has been cancelled.')
            ->assertJsonPath('data.status.value', 'cancelled')
            ->assertJsonPath('data.can_cancel', false);

        $change = Appointment::query()->sole()->statusChanges()->latest('id')->first();
        $this->assertSame('patient', $change->actor_type->value);
        $this->assertNull($change->actor_id);
    }

    public function test_guest_reschedules_with_token(): void
    {
        [$reference, $token] = $this->bookAndGetToken();

        $this->postJson("/api/v1/public/appointments/{$reference}/reschedule", ['start_at' => '2026-12-01T08:30:00+03:00'], [BookingManageToken::HEADER => $token])
            ->assertOk()
            ->assertJsonPath('data.start_at', '2026-12-01T08:30:00+03:00')
            ->assertJsonPath('data.status.value', 'pending');
    }

    public function test_guest_cannot_cancel_inside_cutoff_422(): void
    {
        [$reference, $token] = $this->bookAndGetToken();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 07:30'));
        $token = app(BookingManageToken::class)->issue(Appointment::query()->sole());

        $this->postJson("/api/v1/public/appointments/{$reference}/cancel", [], [BookingManageToken::HEADER => $token])
            ->assertUnprocessable();

        $this->assertSame(AppointmentStatus::Pending, Appointment::query()->sole()->status);
    }

    public function test_per_phone_active_booking_limit_applies(): void
    {
        app(Settings::class)->set('appointments', ['max_active_bookings_per_phone' => 1]);
        $this->bookAndGetToken();

        $this->postJson('/api/v1/public/appointments', $this->booking(['first_name' => 'Baraka', 'date_of_birth' => '2019-01-01', 'start_at' => '2026-12-01T08:00:00+03:00']))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'You already have 1 upcoming appointments. Please attend or cancel one before booking another.');
    }

    public function test_booking_and_lookup_are_rate_limited_per_ip_429(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postJson('/api/v1/public/appointments/lookup', ['reference' => 'APT-AAAAAA', 'phone' => '0712345678'])->assertNotFound();
        }

        $this->postJson('/api/v1/public/appointments/lookup', ['reference' => 'APT-AAAAAA', 'phone' => '0712345678'])->assertTooManyRequests();
    }
}
