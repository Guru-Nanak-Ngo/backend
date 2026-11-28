<?php

namespace Tests\Feature\Actions\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpireUnpaidAppointmentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_expires_only_overdue_unpaid_reservations(): void
    {
        $overdue = Appointment::factory()->status(AppointmentStatus::PendingPayment)->create(['payment_due_at' => now()->subMinute()]);
        $stillOpen = Appointment::factory()->status(AppointmentStatus::PendingPayment)->create(['payment_due_at' => now()->addMinutes(5)]);

        $this->artisan('appointments:expire-unpaid')->expectsOutputToContain('Expired 1 unpaid appointment(s).')->assertSuccessful();

        $this->assertSame(AppointmentStatus::Expired, $overdue->fresh()->status);
        $this->assertSame('system', $overdue->statusChanges()->sole()->actor_type->value);
        $this->assertSame(AppointmentStatus::PendingPayment, $stillOpen->fresh()->status);
    }

    public function test_viewing_an_overdue_reservation_expires_it_lazily(): void
    {
        $this->actingAsRole('receptionist');
        $overdue = Appointment::factory()->status(AppointmentStatus::PendingPayment)->create(['payment_due_at' => now()->subMinute()]);

        $this->getJson("/api/v1/appointments/{$overdue->ulid}")
            ->assertOk()
            ->assertJsonPath('data.status.value', 'expired')
            ->assertJsonPath('data.status.label', 'Expired (unpaid)');
    }
}
