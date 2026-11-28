<?php

namespace Database\Seeders;

use App\Models\LabTest;
use Illuminate\Database\Seeder;

/**
 * The lab test catalogue (reference data; seeded in every environment, idempotent).
 * Reference ranges are adult defaults; the lab can adjust them.
 */
class LabCatalogSeeder extends Seeder
{
    private const POS_NEG = ['Negative', 'Positive'];

    private const DIPSTICK = ['Negative', 'Trace', '1+', '2+', '3+'];

    /**
     * @var array<string, array{name: string, section: string, specimen: string, tat: int, instructions?: string, parameters: list<array<string, mixed>>}>
     */
    public const TESTS = [
        'FBC' => ['name' => 'Full blood count', 'section' => 'haematology', 'specimen' => 'blood', 'tat' => 60, 'instructions' => 'EDTA (purple top) tube', 'parameters' => [
            ['code' => 'HB', 'name' => 'Haemoglobin', 'value_type' => 'numeric', 'unit' => 'g/dL', 'reference_low' => 12, 'reference_high' => 17.5, 'critical_low' => 7, 'critical_high' => 20],
            ['code' => 'WBC', 'name' => 'White cell count', 'value_type' => 'numeric', 'unit' => '×10⁹/L', 'reference_low' => 4, 'reference_high' => 11, 'critical_low' => 2, 'critical_high' => 30],
            ['code' => 'PLT', 'name' => 'Platelets', 'value_type' => 'numeric', 'unit' => '×10⁹/L', 'reference_low' => 150, 'reference_high' => 400, 'critical_low' => 20, 'critical_high' => 1000],
        ]],
        'MAL-RDT' => ['name' => 'Malaria rapid diagnostic test', 'section' => 'parasitology', 'specimen' => 'blood', 'tat' => 20, 'parameters' => [
            ['code' => 'RESULT', 'name' => 'Malaria antigen', 'value_type' => 'choice', 'choices' => ['Negative', 'Positive (P. falciparum)', 'Positive (non-falciparum)', 'Invalid'], 'abnormal_choices' => ['Positive (P. falciparum)', 'Positive (non-falciparum)', 'Invalid']],
        ]],
        'RBS' => ['name' => 'Random blood sugar', 'section' => 'biochemistry', 'specimen' => 'blood', 'tat' => 15, 'parameters' => [
            ['code' => 'GLU', 'name' => 'Glucose', 'value_type' => 'numeric', 'unit' => 'mmol/L', 'reference_low' => 3.9, 'reference_high' => 7.8, 'critical_low' => 2.5, 'critical_high' => 25],
        ]],
        'HBA1C' => ['name' => 'HbA1c', 'section' => 'biochemistry', 'specimen' => 'blood', 'tat' => 120, 'parameters' => [
            ['code' => 'HBA1C', 'name' => 'HbA1c', 'value_type' => 'numeric', 'unit' => '%', 'reference_low' => 4.0, 'reference_high' => 5.6],
        ]],
        'UEC' => ['name' => 'Urea, electrolytes & creatinine', 'section' => 'biochemistry', 'specimen' => 'blood', 'tat' => 120, 'instructions' => 'Plain (red top) or SST tube', 'parameters' => [
            ['code' => 'NA', 'name' => 'Sodium', 'value_type' => 'numeric', 'unit' => 'mmol/L', 'reference_low' => 135, 'reference_high' => 145, 'critical_low' => 120, 'critical_high' => 160],
            ['code' => 'K', 'name' => 'Potassium', 'value_type' => 'numeric', 'unit' => 'mmol/L', 'reference_low' => 3.5, 'reference_high' => 5.1, 'critical_low' => 2.5, 'critical_high' => 6.5],
            ['code' => 'UREA', 'name' => 'Urea', 'value_type' => 'numeric', 'unit' => 'mmol/L', 'reference_low' => 2.5, 'reference_high' => 7.8],
            ['code' => 'CREAT', 'name' => 'Creatinine', 'value_type' => 'numeric', 'unit' => 'µmol/L', 'reference_low' => 60, 'reference_high' => 110, 'critical_high' => 500],
        ]],
        'CRP' => ['name' => 'C-reactive protein', 'section' => 'biochemistry', 'specimen' => 'blood', 'tat' => 60, 'parameters' => [
            ['code' => 'CRP', 'name' => 'CRP', 'value_type' => 'numeric', 'unit' => 'mg/L', 'reference_high' => 10],
        ]],
        'LIPID' => ['name' => 'Lipid profile', 'section' => 'biochemistry', 'specimen' => 'blood', 'tat' => 120, 'instructions' => 'Fasting 10–12 hours preferred', 'parameters' => [
            ['code' => 'TC', 'name' => 'Total cholesterol', 'value_type' => 'numeric', 'unit' => 'mmol/L', 'reference_high' => 5.2],
            ['code' => 'HDL', 'name' => 'HDL cholesterol', 'value_type' => 'numeric', 'unit' => 'mmol/L', 'reference_low' => 1.0],
            ['code' => 'LDL', 'name' => 'LDL cholesterol', 'value_type' => 'numeric', 'unit' => 'mmol/L', 'reference_high' => 3.4],
            ['code' => 'TG', 'name' => 'Triglycerides', 'value_type' => 'numeric', 'unit' => 'mmol/L', 'reference_high' => 1.7],
        ]],
        'URINALYSIS' => ['name' => 'Urinalysis (dipstick)', 'section' => 'clinical_chemistry', 'specimen' => 'urine', 'tat' => 30, 'instructions' => 'Midstream clean-catch sample', 'parameters' => [
            ['code' => 'PROTEIN', 'name' => 'Protein', 'value_type' => 'choice', 'choices' => self::DIPSTICK, 'abnormal_choices' => ['1+', '2+', '3+']],
            ['code' => 'GLUCOSE', 'name' => 'Glucose', 'value_type' => 'choice', 'choices' => self::DIPSTICK, 'abnormal_choices' => ['Trace', '1+', '2+', '3+']],
            ['code' => 'LEUK', 'name' => 'Leukocytes', 'value_type' => 'choice', 'choices' => self::DIPSTICK, 'abnormal_choices' => ['1+', '2+', '3+']],
            ['code' => 'NITRITE', 'name' => 'Nitrite', 'value_type' => 'choice', 'choices' => self::POS_NEG, 'abnormal_choices' => ['Positive']],
        ]],
        'HPYLORI' => ['name' => 'H. pylori stool antigen', 'section' => 'serology', 'specimen' => 'stool', 'tat' => 60, 'parameters' => [
            ['code' => 'RESULT', 'name' => 'H. pylori antigen', 'value_type' => 'choice', 'choices' => self::POS_NEG, 'abnormal_choices' => ['Positive']],
        ]],
        'STOOL-OC' => ['name' => 'Stool for ova & cysts', 'section' => 'parasitology', 'specimen' => 'stool', 'tat' => 60, 'parameters' => [
            ['code' => 'FINDINGS', 'name' => 'Microscopy findings', 'value_type' => 'text'],
        ]],
        'PDT' => ['name' => 'Pregnancy test (urine hCG)', 'section' => 'serology', 'specimen' => 'urine', 'tat' => 15, 'parameters' => [
            ['code' => 'RESULT', 'name' => 'hCG', 'value_type' => 'choice', 'choices' => self::POS_NEG],
        ]],
    ];

    public function run(): void
    {
        foreach (self::TESTS as $code => $definition) {
            $test = LabTest::query()->updateOrCreate(['code' => $code], [
                'name' => $definition['name'],
                'section' => $definition['section'],
                'specimen_type' => $definition['specimen'],
                'turnaround_minutes' => $definition['tat'],
                'instructions' => $definition['instructions'] ?? null,
                'is_active' => true,
            ]);

            foreach ($definition['parameters'] as $order => $parameter) {
                $test->parameters()->updateOrCreate(['code' => $parameter['code']], [
                    'name' => $parameter['name'],
                    'value_type' => $parameter['value_type'],
                    'unit' => $parameter['unit'] ?? null,
                    'reference_low' => $parameter['reference_low'] ?? null,
                    'reference_high' => $parameter['reference_high'] ?? null,
                    'critical_low' => $parameter['critical_low'] ?? null,
                    'critical_high' => $parameter['critical_high'] ?? null,
                    'choices' => $parameter['choices'] ?? null,
                    'abnormal_choices' => $parameter['abnormal_choices'] ?? null,
                    'sort_order' => $order,
                ]);
            }
        }
    }
}
