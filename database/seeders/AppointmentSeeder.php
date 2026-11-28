<?php

namespace Database\Seeders;

use App\Enums\ActorType;
use App\Enums\AppointmentChannel;
use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use App\Enums\VisitType;
use App\Models\Appointment;
use App\Models\AppointmentStatusChange;
use App\Models\Patient;
use App\Models\Practitioner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Sample appointments over the past two weeks and the next two weeks, each with a
 * believable timeline. Slots never collide (one per practitioner per time).
 */
class AppointmentSeeder extends Seeder
{
    public const TARGET = 150;

    public function run(): void
    {
        if (Appointment::query()->exists()) {
            return;
        }

        $practitioners = Practitioner::query()->with('schedules')->get();
        $patients = Patient::query()->inRandomOrder()->limit(120)->get();

        if ($practitioners->isEmpty() || $patients->isEmpty()) {
            return;
        }

        $taken = [];
        $created = 0;
        $attempts = 0;

        while ($created < self::TARGET && $attempts++ < self::TARGET * 10) {
            $practitioner = $practitioners->random();
            $date = CarbonImmutable::today()->addDays(random_int(-14, 14));
            $schedule = $practitioner->schedules->firstWhere('day_of_week', $date->dayOfWeek);

            if ($schedule === null) {
                continue;
            }

            $start = $date->setTimeFromTimeString($schedule->start_time)->addMinutes(30 * random_int(0, 5));
            $key = $practitioner->id.'|'.$start->format('Y-m-d H:i');

            if (isset($taken[$key])) {
                continue;
            }
            $taken[$key] = true;

            $this->createAppointment($practitioner, $patients->random(), $start);
            $created++;
        }
    }

    private function createAppointment(Practitioner $practitioner, Patient $patient, CarbonImmutable $start): void
    {
        $isPast = $start->isPast();
        $channel = fake()->randomElement([AppointmentChannel::Staff, AppointmentChannel::Staff, AppointmentChannel::PublicWeb, AppointmentChannel::PatientApp, AppointmentChannel::WalkIn]);

        $status = $isPast
            ? fake()->randomElement([AppointmentStatus::Completed, AppointmentStatus::Completed, AppointmentStatus::Completed, AppointmentStatus::NoShow, AppointmentStatus::Cancelled])
            : fake()->randomElement([AppointmentStatus::Approved, AppointmentStatus::Approved, AppointmentStatus::Pending, AppointmentStatus::Cancelled, AppointmentStatus::Rejected]);

        $bookedAt = $start->subDays(random_int(1, 10))->setTime(random_int(8, 18), random_int(0, 59));

        $appointment = Appointment::withoutAuditing(fn () => Appointment::query()->create([
            'reference' => Appointment::generateReference(),
            'patient_id' => $patient->id,
            'department_id' => $practitioner->department_id,
            'practitioner_id' => $practitioner->id,
            'start_at' => $start,
            'end_at' => $start->addMinutes(30),
            'visit_type' => fake()->randomElement(VisitType::cases()),
            'reason' => fake()->randomElement(['Headache', 'Follow-up review', 'Persistent cough', 'Routine check-up', 'Back pain', 'Skin rash', null]),
            'channel' => $channel,
            'status' => $status,
            'approved_at' => in_array($status, [AppointmentStatus::Approved, AppointmentStatus::Completed, AppointmentStatus::NoShow], true) ? $bookedAt->addHour() : null,
            'cancelled_at' => $status === AppointmentStatus::Cancelled ? $bookedAt->addDay() : null,
            'cancellation_reason' => $status === AppointmentStatus::Cancelled ? 'Patient requested' : null,
            'rejection_reason' => $status === AppointmentStatus::Rejected ? 'Clinic fully booked, please choose another day' : null,
            'checked_in_at' => $status === AppointmentStatus::Completed ? $start->subMinutes(10) : null,
            'started_at' => $status === AppointmentStatus::Completed ? $start : null,
            'completed_at' => $status === AppointmentStatus::Completed ? $start->addMinutes(25) : null,
            'no_show_at' => $status === AppointmentStatus::NoShow ? $start->addMinutes(30) : null,
            'payment_status' => 'not_required',
            'created_at' => $bookedAt,
            'updated_at' => $bookedAt,
        ]));

        $initial = $channel->isSelfService() ? AppointmentStatus::Pending : AppointmentStatus::Approved;
        $timeline = [[AppointmentEvent::Booked, null, $initial, $bookedAt]];

        $path = match ($status) {
            AppointmentStatus::Completed => [[AppointmentEvent::CheckedIn, AppointmentStatus::CheckedIn, $start->subMinutes(10)], [AppointmentEvent::Started, AppointmentStatus::InProgress, $start], [AppointmentEvent::Completed, AppointmentStatus::Completed, $start->addMinutes(25)]],
            AppointmentStatus::NoShow => [[AppointmentEvent::NoShow, AppointmentStatus::NoShow, $start->addMinutes(30)]],
            AppointmentStatus::Cancelled => [[AppointmentEvent::Cancelled, AppointmentStatus::Cancelled, $bookedAt->addDay()]],
            AppointmentStatus::Rejected => [[AppointmentEvent::Rejected, AppointmentStatus::Rejected, $bookedAt->addHour()]],
            default => [],
        };

        if ($initial === AppointmentStatus::Pending && $status !== AppointmentStatus::Pending && $status !== AppointmentStatus::Rejected && $status !== AppointmentStatus::Cancelled) {
            array_unshift($path, [AppointmentEvent::Approved, AppointmentStatus::Approved, $bookedAt->addHour()]);
        }

        $previous = $initial;
        foreach ($path as [$event, $to, $at]) {
            $timeline[] = [$event, $previous, $to, $at];
            $previous = $to;
        }

        foreach ($timeline as [$event, $from, $to, $at]) {
            AppointmentStatusChange::query()->create([
                'appointment_id' => $appointment->id,
                'event' => $event,
                'from_status' => $from,
                'to_status' => $to,
                'actor_type' => $event === AppointmentEvent::Booked && $channel->isSelfService() ? ActorType::Patient : ActorType::Staff,
                'created_at' => $at,
            ]);
        }
    }
}
