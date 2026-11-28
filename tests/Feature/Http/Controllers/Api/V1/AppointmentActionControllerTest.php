<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\Practitioner;
use App\Models\Visit;
use App\Notifications\AppointmentUpdate;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AppointmentActionControllerTest extends TestCase
{
    use RefreshDatabase;

    private Practitioner $practitioner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-30 07:30'));
        $this->practitioner = Practitioner::factory()->workingDays([1, 2], '08:00', '10:00')->create();
    }

    private function appointment(AppointmentStatus $status = AppointmentStatus::Approved, string $at = '2026-11-30 09:00', array $attributes = []): Appointment
    {
        return Appointment::factory()->for($this->practitioner)->status($status)->at($at)->create($attributes);
    }

    public function test_receptionist_approves_pending_request(): void
    {
        $receptionist = $this->actingAsRole('receptionist');
        $appointment = $this->appointment(AppointmentStatus::Pending);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/approve")
            ->assertOk()
            ->assertJsonPath('message', 'Appointment approved.')
            ->assertJsonPath('data.status.value', 'approved')
            ->assertJsonPath('data.timeline.0.event', 'approved');

        $this->assertSame($receptionist->id, $appointment->fresh()->approved_by);
        $this->assertSame(1, AuditLog::query()->where('event', 'appointment_approved')->count());
    }

    public function test_approving_a_confirmed_appointment_returns_422(): void
    {
        $this->actingAsRole('receptionist');
        $appointment = $this->appointment();

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/approve")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Only appointments awaiting approval can be approved.');
    }

    public function test_reject_requires_a_reason_422(): void
    {
        $this->actingAsRole('receptionist');
        $appointment = $this->appointment(AppointmentStatus::Pending);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/reject")
            ->assertUnprocessable()
            ->assertJsonPath('errors.reason.0', 'The reason field is required.');
    }

    public function test_reject_declines_with_reason(): void
    {
        $this->actingAsRole('receptionist');
        $appointment = $this->appointment(AppointmentStatus::Pending);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/reject", ['reason' => 'Doctor on emergency call'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'Doctor on emergency call');
    }

    public function test_cancel_records_who_and_why(): void
    {
        $receptionist = $this->actingAsRole('receptionist');
        $appointment = $this->appointment();

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/cancel", ['reason' => 'Patient called'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled')
            ->assertJsonPath('data.cancellation_reason', 'Patient called');

        $this->assertSame($receptionist->id, $appointment->fresh()->cancelled_by);
    }

    public function test_cannot_cancel_a_completed_appointment_422(): void
    {
        $this->actingAsRole('receptionist');
        $appointment = $this->appointment(AppointmentStatus::Completed);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/cancel", ['reason' => 'x'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Cannot cancel an appointment that is completed.');
    }

    public function test_reschedule_moves_to_open_slot_and_keeps_confirmation(): void
    {
        $this->actingAsRole('receptionist');
        $appointment = $this->appointment();

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/reschedule", ['start_at' => '2026-12-01T08:30:00+03:00', 'reason' => 'Clinic overbooked'])
            ->assertOk()
            ->assertJsonPath('data.start_at', '2026-12-01T08:30:00+03:00')
            ->assertJsonPath('data.status.value', 'approved')
            ->assertJsonPath('data.reschedule_count', 1)
            ->assertJsonPath('data.timeline.0.meta.from_start', '2026-11-30T09:00:00+03:00');
    }

    public function test_reschedule_to_another_doctor_moves_department(): void
    {
        $this->actingAsRole('receptionist');
        $appointment = $this->appointment();
        $other = Practitioner::factory()->workingDays([2], '08:00', '10:00')->create();

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/reschedule", ['start_at' => '2026-12-01T08:00:00+03:00', 'practitioner' => $other->ulid])
            ->assertOk()
            ->assertJsonPath('data.practitioner.id', $other->ulid);

        $this->assertSame($other->department_id, $appointment->fresh()->department_id);
    }

    public function test_reschedule_into_taken_slot_returns_409(): void
    {
        $this->actingAsRole('receptionist');
        $appointment = $this->appointment();
        $this->appointment(at: '2026-12-01 08:00');

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/reschedule", ['start_at' => '2026-12-01T08:00:00+03:00'])
            ->assertStatus(409);
    }

    public function test_reschedule_to_same_time_returns_422(): void
    {
        $this->actingAsRole('receptionist');
        $appointment = $this->appointment();

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/reschedule", ['start_at' => '2026-11-30T09:00:00+03:00'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Choose a different time to reschedule.');
    }

    public function test_check_in_assigns_sequential_queue_numbers_per_practitioner(): void
    {
        $this->actingAsRole('receptionist');
        $first = $this->appointment(at: '2026-11-30 09:00');
        $second = $this->appointment(at: '2026-11-30 08:00');

        $this->postJson("/api/v1/appointments/{$first->ulid}/check-in")
            ->assertOk()
            ->assertJsonPath('message', 'Checked in. Queue number 1.')
            ->assertJsonPath('data.queue_number', 1);
        $this->postJson("/api/v1/appointments/{$second->ulid}/check-in")->assertOk()->assertJsonPath('data.queue_number', 2);
    }

    public function test_check_in_on_another_day_returns_422(): void
    {
        $this->actingAsRole('receptionist');
        $appointment = $this->appointment(at: '2026-12-01 09:00');

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/check-in")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Check-in is only possible on the day of the appointment.');
    }

    public function test_check_in_is_blocked_while_fee_is_unpaid(): void
    {
        $this->actingAsRole('receptionist');
        $appointment = $this->appointment(attributes: ['payment_status' => 'unpaid', 'fee_amount' => 1000]);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/check-in")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The appointment fee must be paid or waived before check-in.');
    }

    public function test_doctor_runs_the_consultation_from_start_to_completion(): void
    {
        $this->actingAsRole('doctor');
        $appointment = $this->appointment(AppointmentStatus::CheckedIn);
        Visit::factory()->for($appointment->patient)->create(['triage_status' => 'done', 'triage_priority' => 'standard']);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/start")->assertOk()->assertJsonPath('data.status.value', 'in_progress');
        $this->postJson("/api/v1/appointments/{$appointment->ulid}/complete", ['note' => 'Review in 2 weeks'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'completed')
            ->assertJsonPath('data.allowed_actions', []);

        $this->assertNotNull($appointment->fresh()->completed_at);
    }

    public function test_completing_before_start_returns_422(): void
    {
        $this->actingAsRole('doctor');
        $appointment = $this->appointment();

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/complete")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Cannot complete an appointment that is confirmed.');
    }

    public function test_no_show_before_start_time_returns_422(): void
    {
        $this->actingAsRole('receptionist');
        $appointment = $this->appointment();

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/no-show")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Cannot mark as no-show before the appointment time.');
    }

    public function test_no_show_after_start_time(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 09:20'));
        $this->actingAsRole('receptionist');
        $appointment = $this->appointment();

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/no-show")->assertOk()->assertJsonPath('data.status.value', 'no_show');
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function forbiddenActions(): array
    {
        return [
            'nurse approves' => ['nurse', 'pending', 'approve'],
            'doctor approves' => ['doctor', 'pending', 'approve'],
            'doctor cancels' => ['doctor', 'approved', 'cancel'],
            'receptionist starts consultation' => ['receptionist', 'checked_in', 'start'],
            'nurse completes' => ['nurse', 'in_progress', 'complete'],
            'accountant checks in' => ['accountant', 'approved', 'check-in'],
            'patient approves' => ['patient', 'pending', 'approve'],
        ];
    }

    #[DataProvider('forbiddenActions')]
    public function test_role_without_permission_gets_403(string $role, string $status, string $action): void
    {
        $this->actingAsRole($role);
        $appointment = $this->appointment(AppointmentStatus::from($status));

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/{$action}", ['reason' => 'x'])->assertForbidden();

        $this->assertSame($status, $appointment->fresh()->status->value);
    }

    public function test_allowed_actions_reflect_role_and_status(): void
    {
        $this->actingAsRole('receptionist');
        $pending = $this->appointment(AppointmentStatus::Pending);

        $this->getJson("/api/v1/appointments/{$pending->ulid}")
            ->assertJsonPath('data.allowed_actions', ['approve', 'reject', 'reschedule', 'cancel']);
    }

    public function test_patient_with_email_is_notified_on_approval(): void
    {
        Notification::fake();
        $this->actingAsRole('receptionist');
        $appointment = $this->appointment(AppointmentStatus::Pending, attributes: [
            'patient_id' => Patient::factory()->create(['email' => 'amina@example.com'])->id,
        ]);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/approve")->assertOk();

        Notification::assertSentOnDemand(AppointmentUpdate::class, function (AppointmentUpdate $notification, array $channels, AnonymousNotifiable $notifiable) use ($appointment) {
            return $notifiable->routes['mail'] === 'amina@example.com'
                && $notification->appointment->is($appointment)
                && $notification->subject() === 'Appointment confirmed';
        });
    }

    public function test_patient_without_email_is_not_notified(): void
    {
        Notification::fake();
        $this->actingAsRole('receptionist');
        $appointment = $this->appointment(AppointmentStatus::Pending, attributes: [
            'patient_id' => Patient::factory()->create(['email' => null])->id,
        ]);

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/approve")->assertOk();

        Notification::assertNothingSent();
    }

    public function test_notification_mail_renders_appointment_details(): void
    {
        $appointment = $this->appointment(attributes: ['patient_id' => Patient::factory()->create(['first_name' => 'Amina'])->id]);

        $mail = (new AppointmentUpdate($appointment, AppointmentEvent::Approved))->toMail(new AnonymousNotifiable);

        $this->assertSame('Appointment confirmed – '.$appointment->reference, $mail->subject);
        $this->assertSame('Hello Amina,', $mail->greeting);
        $this->assertContains('When: Monday 30 November 2026 at 09:00', $mail->introLines);
    }
}
