<?php

namespace Database\Seeders;

use App\Enums\ScheduleExceptionType;
use App\Enums\VisitType;
use App\Models\AppointmentFee;
use App\Models\Department;
use App\Models\Practitioner;
use App\Models\PractitionerSchedule;
use App\Models\ScheduleException;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Departments, a practitioner profile + weekly schedule for every doctor,
 * a public holiday and sample prices (fees stay disabled until an admin enables them).
 */
class ClinicSeeder extends Seeder
{
    /**
     * @var array<string, array{0: string, 1: int, 2: bool}> name => [description, slot minutes, public]
     */
    public const DEPARTMENTS = [
        'General OPD' => ['Outpatient consultations for adults', 20, true],
        'Paediatrics' => ['Child health, immunisation and growth monitoring', 30, true],
        'Maternity & ANC' => ['Antenatal and postnatal clinics', 30, true],
        'Dental Clinic' => ['Check-ups, fillings and extractions', 30, true],
        'Eye Clinic' => ['Vision tests and eye conditions', 30, true],
        'ENT' => ['Ear, nose and throat', 30, true],
        'Physiotherapy' => ['Rehabilitation and physical therapy', 45, true],
        'Dermatology' => ['Skin conditions', 30, false],
    ];

    public function run(): void
    {
        $departments = collect(self::DEPARTMENTS)->keys()->values()->map(fn (string $name, int $index) => Department::withoutAuditing(
            fn () => Department::query()->updateOrCreate(['slug' => Str::slug($name)], [
                'name' => $name,
                'description' => self::DEPARTMENTS[$name][0],
                'default_slot_minutes' => self::DEPARTMENTS[$name][1],
                'is_public' => self::DEPARTMENTS[$name][2],
                'is_active' => true,
                'sort_order' => $index + 1,
            ])
        ));

        $doctors = User::role('doctor')->where('status', 'active')->orderBy('id')->get();

        foreach ($doctors as $index => $doctor) {
            $department = $departments[$index % $departments->count()];

            Practitioner::withoutAuditing(function () use ($doctor, $department): void {
                $practitioner = Practitioner::query()->firstOrCreate(['user_id' => $doctor->id], [
                    'department_id' => $department->id,
                    'title' => 'Dr.',
                    'specialty' => $department->name,
                    'bio' => "Consultant at the {$department->name}.",
                ]);

                if ($practitioner->schedules()->doesntExist()) {
                    PractitionerSchedule::withoutAuditing(function () use ($practitioner): void {
                        foreach ([1, 2, 3, 4, 5] as $day) {
                            $practitioner->schedules()->create(['day_of_week' => $day, 'start_time' => '08:00', 'end_time' => '13:00']);
                            $practitioner->schedules()->create(['day_of_week' => $day, 'start_time' => '14:00', 'end_time' => '17:00']);
                        }
                        $practitioner->schedules()->create(['day_of_week' => 6, 'start_time' => '09:00', 'end_time' => '13:00']);
                    });
                }
            });
        }

        ScheduleException::withoutAuditing(fn () => ScheduleException::query()->firstOrCreate(
            ['practitioner_id' => null, 'date' => now()->year.'-12-12'],
            ['type' => ScheduleExceptionType::Unavailable, 'reason' => 'Jamhuri Day'],
        ));

        AppointmentFee::withoutAuditing(function () use ($departments): void {
            if (AppointmentFee::query()->exists()) {
                return;
            }

            AppointmentFee::query()->create(['label' => 'Consultation', 'amount' => 1000]);
            AppointmentFee::query()->create(['label' => 'Follow-up visit', 'visit_type' => VisitType::FollowUp, 'amount' => 500]);
            AppointmentFee::query()->create(['label' => 'Dental consultation', 'department_id' => $departments[3]->id, 'amount' => 1500]);
            AppointmentFee::query()->create(['label' => 'Physiotherapy session', 'department_id' => $departments[6]->id, 'amount' => 2000]);
        });
    }
}
