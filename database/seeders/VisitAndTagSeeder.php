<?php

namespace Database\Seeders;

use App\Enums\HospitalVisitType;
use App\Enums\TagReleaseReason;
use App\Enums\TagStatus;
use App\Enums\VisitStatus;
use App\Models\Patient;
use App\Models\PatientTag;
use App\Models\TagAssignment;
use App\Models\Visit;
use Illuminate\Database\Seeder;

/**
 * 200 wristband tags (30 with RFID chips), patients currently in the hospital wearing
 * them, past visits whose tags were released at checkout, and two lost tags.
 */
class VisitAndTagSeeder extends Seeder
{
    public const TAGS = 200;

    public const WITH_RFID = 30;

    public function run(): void
    {
        if (PatientTag::query()->exists()) {
            return;
        }

        Visit::withoutAuditing(function (): void {
            $tags = collect(range(1, self::TAGS))->map(fn (int $number) => PatientTag::query()->create([
                'label' => 'Wristbands A',
                'status' => TagStatus::Available,
                'rfid_uid' => $number <= self::WITH_RFID ? strtoupper('04'.bin2hex(random_bytes(6))) : null,
            ]));

            $patients = Patient::query()->inRandomOrder()->limit(18)->get();
            $current = $patients->take(12)->values();

            foreach ($current as $index => $patient) {
                [$type, $location] = match (true) {
                    $index < 8 => [HospitalVisitType::Outpatient, null],
                    $index < 11 => [HospitalVisitType::Inpatient, 'Ward '.($index - 7).', Bed '.(2 * $index)],
                    default => [HospitalVisitType::Emergency, 'Casualty'],
                };

                $visit = Visit::query()->create([
                    'patient_id' => $patient->id,
                    'type' => $type,
                    'status' => VisitStatus::Active,
                    'location' => $location,
                    'opened_at' => now()->subHours($type === HospitalVisitType::Inpatient ? 30 + $index : 1 + $index % 4),
                ]);

                $tag = $tags[$index];
                $assignment = TagAssignment::query()->create([
                    'patient_tag_id' => $tag->id, 'patient_id' => $patient->id, 'visit_id' => $visit->id, 'assigned_at' => $visit->opened_at,
                ]);
                $tag->update(['status' => TagStatus::Assigned, 'current_assignment_id' => $assignment->id]);
            }

            foreach ($patients->slice(12)->values() as $index => $patient) {
                $openedAt = now()->subDays(3 + $index)->setTime(9, 0);
                $visit = Visit::query()->create([
                    'patient_id' => $patient->id,
                    'type' => HospitalVisitType::Outpatient,
                    'status' => VisitStatus::CheckedOut,
                    'opened_at' => $openedAt,
                    'closed_at' => $openedAt->addHours(3),
                    'checkout_reason' => 'Treated and discharged',
                ]);

                TagAssignment::query()->create([
                    'patient_tag_id' => $tags[20 + $index]->id, 'patient_id' => $patient->id, 'visit_id' => $visit->id,
                    'assigned_at' => $openedAt, 'released_at' => $openedAt->addHours(3), 'release_reason' => TagReleaseReason::Checkout,
                ]);
            }

            $tags->slice(-2)->each->update(['status' => TagStatus::Lost, 'lost_at' => now()->subDay()]);
        });
    }
}
