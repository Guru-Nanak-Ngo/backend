<?php

namespace Database\Seeders;

use App\Enums\LabPriority;
use App\Models\LabOrder;
use App\Models\User;
use App\Models\Visit;
use App\Services\Lab\LabWorkflow;
use Illuminate\Database\Seeder;

/**
 * Lab test data for patients in the hospital: orders waiting for collection, samples
 * waiting for results, and completed results including abnormal and critical values.
 * Idempotent: skipped once any lab order exists.
 */
class LabOrderSeeder extends Seeder
{
    public function run(LabWorkflow $lab): void
    {
        $doctor = User::query()->where('email', 'doctor@gurunanak.test')->first();
        $tech = User::query()->where('email', 'lab.technician@gurunanak.test')->first();

        if ($doctor === null || $tech === null || LabOrder::query()->exists()) {
            return;
        }

        $visits = Visit::query()->active()->orderBy('id')->limit(8)->get()->values();

        LabOrder::withoutAuditing(function () use ($visits, $lab, $doctor, $tech): void {
            foreach ($visits as $index => $visit) {
                [$tests, $priority, $stage] = match ($index % 4) {
                    0 => [['FBC', 'MAL-RDT'], LabPriority::Urgent, 'ordered'],
                    1 => [['RBS', 'URINALYSIS'], LabPriority::Routine, 'collected'],
                    2 => [['FBC', 'CRP'], LabPriority::Stat, 'completed_critical'],
                    default => [['MAL-RDT', 'RBS'], LabPriority::Routine, 'completed'],
                };

                $order = $lab->place($visit, $tests, $priority, $doctor, 'Fever, rule out malaria and infection.');

                if ($stage === 'ordered') {
                    continue;
                }

                $lab->collect($order, $tech);

                if ($stage === 'collected') {
                    continue;
                }

                foreach ($order->items()->with('test.parameters')->get() as $item) {
                    $lab->recordResults($item, $this->values($item->test->code, $stage === 'completed_critical'), $tech);
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    private function values(string $code, bool $critical): array
    {
        return match ($code) {
            'FBC' => $critical ? ['HB' => '6.4', 'WBC' => '18.2', 'PLT' => '95'] : ['HB' => '13.8', 'WBC' => '7.1', 'PLT' => '250'],
            'CRP' => ['CRP' => $critical ? '96' : '4'],
            'MAL-RDT' => ['RESULT' => 'Positive (P. falciparum)'],
            'RBS' => ['GLU' => '6.2'],
            'URINALYSIS' => ['PROTEIN' => 'Negative', 'GLUCOSE' => 'Negative', 'LEUK' => '1+', 'NITRITE' => 'Negative'],
            default => [],
        };
    }
}
