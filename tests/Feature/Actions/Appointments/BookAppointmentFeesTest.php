<?php

namespace Tests\Feature\Actions\Appointments;

use App\Actions\Appointments\BookAppointment;
use App\Enums\AppointmentChannel;
use App\Enums\AppointmentStatus;
use App\Enums\PaymentStatus;
use App\Models\Appointment;
use App\Models\AppointmentFee;
use App\Models\Department;
use App\Models\Patient;
use App\Models\Practitioner;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookAppointmentFeesTest extends TestCase
{
    use RefreshDatabase;

    private Practitioner $practitioner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00'));
        $this->practitioner = Practitioner::factory()->for(Department::factory())->workingDays([1], '08:00', '10:00')->create();
        AppointmentFee::factory()->create(['department_id' => $this->practitioner->department_id, 'amount' => 1200]);
    }

    private function enableFees(string $timing): void
    {
        app(Settings::class)->set('billing', ['appointment_fees_enabled' => true, 'payment_timing' => $timing, 'payment_window_minutes' => 15]);
    }

    private function book(AppointmentChannel $channel): Appointment
    {
        return app(BookAppointment::class)->handle(Patient::factory()->create(), $this->practitioner, null, CarbonImmutable::parse('2026-11-30 09:00'), $channel);
    }

    public function test_free_while_fees_disabled(): void
    {
        $appointment = $this->book(AppointmentChannel::PublicWeb);

        $this->assertSame(PaymentStatus::NotRequired, $appointment->payment_status);
        $this->assertSame('0.00', $appointment->fee_amount);
    }

    public function test_pay_at_booking_holds_public_booking_until_paid(): void
    {
        $this->enableFees('at_booking');

        $appointment = $this->book(AppointmentChannel::PublicWeb);

        $this->assertSame(AppointmentStatus::PendingPayment, $appointment->status);
        $this->assertSame(PaymentStatus::Unpaid, $appointment->payment_status);
        $this->assertSame('1200.00', $appointment->fee_amount);
        $this->assertSame('2026-11-29 12:15', $appointment->payment_due_at->format('Y-m-d H:i'));
        $this->assertSame(1200, $appointment->statusChanges()->sole()->meta['fee']);
    }

    public function test_pay_at_booking_does_not_hold_staff_bookings(): void
    {
        $this->enableFees('at_booking');

        $appointment = $this->book(AppointmentChannel::Staff);

        $this->assertSame(AppointmentStatus::Approved, $appointment->status);
        $this->assertSame(PaymentStatus::Unpaid, $appointment->payment_status);
        $this->assertNull($appointment->payment_due_at);
    }

    public function test_pay_at_reception_books_normally_with_unpaid_fee(): void
    {
        $this->enableFees('at_reception');

        $appointment = $this->book(AppointmentChannel::PublicWeb);

        $this->assertSame(AppointmentStatus::Pending, $appointment->status);
        $this->assertSame(PaymentStatus::Unpaid, $appointment->payment_status);
    }

    public function test_price_is_snapshotted_at_booking(): void
    {
        $this->enableFees('at_reception');
        $appointment = $this->book(AppointmentChannel::Staff);

        AppointmentFee::query()->update(['amount' => 5000]);

        $this->assertSame('1200.00', $appointment->fresh()->fee_amount);
    }
}
