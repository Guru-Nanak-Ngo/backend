<?php

namespace Tests\Feature\Actions\Appointments;

use App\Actions\Appointments\BookAppointment;
use App\Enums\AppointmentChannel;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Patient;
use App\Models\Practitioner;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Monday 2026-11-30, practitioners work 08:00–10:00 in 30 minute slots.
 */
class BookAppointmentTest extends TestCase
{
    use RefreshDatabase;

    private const SLOT = '2026-11-30 09:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00'));
    }

    private function book(Patient $patient, ?Practitioner $practitioner, AppointmentChannel $channel = AppointmentChannel::Staff, ?Department $department = null, string $start = self::SLOT): Appointment
    {
        return app(BookAppointment::class)->handle($patient, $practitioner, $department, CarbonImmutable::parse($start), $channel);
    }

    private function assertRefused(callable $callback, int $status, string $message): void
    {
        try {
            $callback();
            $this->fail('Expected the booking to be refused.');
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
            $this->assertSame($message, $exception->getMessage());
        }
    }

    public function test_staff_booking_is_confirmed_immediately_by_default(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '10:00')->create();

        $appointment = $this->book(Patient::factory()->create(), $practitioner);

        $this->assertSame(AppointmentStatus::Approved, $appointment->status);
        $this->assertSame('2026-11-30 09:30', $appointment->end_at->format('Y-m-d H:i'));
        $this->assertMatchesRegularExpression('/^APT-[A-HJ-NP-Z2-9]{6}$/', $appointment->reference);
        $this->assertNotNull($appointment->approved_at);
    }

    public function test_staff_booking_needs_approval_when_setting_enabled(): void
    {
        app(Settings::class)->set('appointments', ['require_approval_staff' => true]);
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '10:00')->create();

        $this->assertSame(AppointmentStatus::Pending, $this->book(Patient::factory()->create(), $practitioner)->status);
    }

    public function test_public_booking_awaits_approval_by_default(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '10:00')->create();

        $appointment = $this->book(Patient::factory()->create(), $practitioner, AppointmentChannel::PublicWeb);

        $this->assertSame(AppointmentStatus::Pending, $appointment->status);
        $this->assertNull($appointment->approved_at);
    }

    public function test_booking_writes_timeline_and_audit_entries(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '10:00')->create();

        $appointment = $this->book(Patient::factory()->create(), $practitioner);

        $change = $appointment->statusChanges()->sole();
        $this->assertSame('booked', $change->event->value);
        $this->assertNull($change->from_status);
        $this->assertSame('approved', $change->to_status->value);
        $this->assertSame(1, AuditLog::query()->where('event', 'appointment_booked')->where('auditable_id', $appointment->ulid)->count());
        $this->assertSame(0, AuditLog::query()->where('event', 'created')->where('auditable_type', 'appointment')->count());
    }

    public function test_taken_slot_is_refused_with_409(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '10:00')->create();
        $this->book(Patient::factory()->create(), $practitioner);

        $this->assertRefused(fn () => $this->book(Patient::factory()->create(), $practitioner), 409, 'This time slot is no longer available. Please choose another time.');
    }

    public function test_capacity_above_one_allows_parallel_bookings(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '10:00', 30, capacity: 2)->create();

        $this->book(Patient::factory()->create(), $practitioner);
        $this->book(Patient::factory()->create(), $practitioner);

        $this->assertRefused(fn () => $this->book(Patient::factory()->create(), $practitioner), 409, 'This time slot is no longer available. Please choose another time.');
    }

    public function test_cancelled_booking_frees_the_slot(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '10:00')->create();
        $this->book(Patient::factory()->create(), $practitioner)->update(['status' => AppointmentStatus::Cancelled]);

        $this->assertSame(AppointmentStatus::Approved, $this->book(Patient::factory()->create(), $practitioner)->status);
    }

    public function test_expired_unpaid_hold_frees_the_slot(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '10:00')->create();
        Appointment::factory()->for($practitioner)->at(self::SLOT)->status(AppointmentStatus::PendingPayment)
            ->create(['payment_due_at' => now()->subMinute()]);

        $this->assertSame(AppointmentStatus::Approved, $this->book(Patient::factory()->create(), $practitioner)->status);
    }

    public function test_unexpired_unpaid_hold_keeps_the_slot(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '10:00')->create();
        Appointment::factory()->for($practitioner)->at(self::SLOT)->status(AppointmentStatus::PendingPayment)
            ->create(['payment_due_at' => now()->addMinutes(10)]);

        $this->assertRefused(fn () => $this->book(Patient::factory()->create(), $practitioner), 409, 'This time slot is no longer available. Please choose another time.');
    }

    public function test_time_outside_schedule_is_refused_with_409(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '10:00')->create();

        $this->assertRefused(fn () => $this->book(Patient::factory()->create(), $practitioner, start: '2026-11-30 09:15'), 409, 'This time slot is no longer available. Please choose another time.');
    }

    public function test_patient_cannot_be_double_booked_with_another_doctor(): void
    {
        $patient = Patient::factory()->create();
        $this->book($patient, Practitioner::factory()->workingDays([1], '08:00', '10:00')->create());

        $this->assertRefused(
            fn () => $this->book($patient, Practitioner::factory()->workingDays([1], '08:00', '10:00')->create()),
            409,
            'The patient already has an appointment at this time.',
        );
    }

    public function test_any_doctor_assigns_the_least_busy_practitioner(): void
    {
        $department = Department::factory()->create();
        $busy = Practitioner::factory()->for($department)->workingDays([1], '08:00', '10:00')->create();
        $free = Practitioner::factory()->for($department)->workingDays([1], '08:00', '10:00')->create();
        Appointment::factory()->for($busy)->at('2026-11-30 08:00')->create();

        $appointment = $this->book(Patient::factory()->create(), null, department: $department);

        $this->assertSame($free->id, $appointment->practitioner_id);
        $this->assertSame($department->id, $appointment->department_id);
    }

    public function test_any_doctor_falls_back_to_whoever_is_free(): void
    {
        $department = Department::factory()->create();
        $first = Practitioner::factory()->for($department)->workingDays([1], '08:00', '10:00')->create();
        $second = Practitioner::factory()->for($department)->workingDays([1], '08:00', '10:00')->create();
        Appointment::factory()->for($first)->at(self::SLOT)->create();

        $this->assertSame($second->id, $this->book(Patient::factory()->create(), null, department: $department)->practitioner_id);
    }

    public function test_practitioner_from_another_department_is_refused_with_422(): void
    {
        $practitioner = Practitioner::factory()->workingDays([1])->create();

        $this->assertRefused(
            fn () => $this->book(Patient::factory()->create(), $practitioner, department: Department::factory()->create()),
            422,
            'The practitioner does not work in this department.',
        );
    }

    public function test_self_service_cannot_book_offline_practitioner(): void
    {
        $practitioner = Practitioner::factory()->offline()->workingDays([1], '08:00', '10:00')->create();

        $this->assertRefused(fn () => $this->book(Patient::factory()->create(), $practitioner, AppointmentChannel::PublicWeb), 422, 'This practitioner does not accept online bookings.');
        $this->assertSame(AppointmentStatus::Approved, $this->book(Patient::factory()->create(), $practitioner)->status);
    }

    public function test_self_service_cannot_book_internal_department(): void
    {
        $practitioner = Practitioner::factory()->for(Department::factory()->internal())->workingDays([1], '08:00', '10:00')->create();

        $this->assertRefused(fn () => $this->book(Patient::factory()->create(), $practitioner, AppointmentChannel::PublicWeb), 422, 'This department does not accept online bookings.');
    }

    public function test_self_service_respects_active_booking_limit_per_phone(): void
    {
        app(Settings::class)->set('appointments', ['max_active_bookings_per_phone' => 1]);
        $practitioner = Practitioner::factory()->workingDays([1], '08:00', '10:00')->create();
        $parent = Patient::factory()->create(['phone' => '254711000111']);
        $child = Patient::factory()->create(['phone' => '254711000111']);
        $this->book($parent, $practitioner, AppointmentChannel::PublicWeb, start: '2026-11-30 08:00');

        $this->assertRefused(
            fn () => $this->book($child, $practitioner, AppointmentChannel::PublicWeb),
            422,
            'You already have 1 upcoming appointments. Please attend or cancel one before booking another.',
        );
    }
}
