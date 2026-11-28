<?php

namespace App\Services\Ai;

use App\Models\Consultation;
use App\Models\ConsultationSegment;
use App\Models\VitalSign;

/**
 * Drafts structured consultation notes from the transcript and the nurse's observations.
 * The draft is decision support: the doctor reviews, edits and signs it.
 */
class ConsultationNoteWriter
{
    public const SYSTEM_PROMPT = <<<'TXT'
    You are a clinical documentation assistant at Guru Nanak Hospital in Kenya. You turn a doctor–patient consultation transcript into structured consultation notes that the doctor will review, correct and sign.

    Rules:
    - Use only information stated in the transcript or given in the patient context (vital signs, triage). Never invent symptoms, examination findings, results, diagnoses or medications.
    - Where something was not discussed (for example no examination was described), write "Not documented" in that field and add it to missing_information.
    - List medications only when the doctor clearly prescribed or continued them, with dose, route, frequency and duration exactly as said; use null for any part not stated.
    - Diagnoses: use certainty "confirmed" only if the doctor stated it as established, "provisional" for the working diagnosis, "differential" for possibilities mentioned. Give an ICD-10 code only when you are confident; otherwise null.
    - The transcript comes from automatic speech recognition, may mix English and Swahili, and may contain recognition errors and speaker overlap. Write the notes in clear clinical English. If a word looks mis-transcribed and the meaning is unclear, do not guess: mention it in missing_information.
    - red_flags: urgent concerns from the vital signs or the conversation that the doctor should not miss.
    - Be concise and clinical. Do not add advice beyond what the doctor said, except patient_advice may restate the advice the doctor gave the patient in plain language.
    TXT;

    public function __construct(private ClaudeClient $claude) {}

    /**
     * @return array{notes: array<string, mixed>, model: string}
     */
    public function write(Consultation $consultation): array
    {
        $consultation->loadMissing(['patient', 'appointment', 'visit.latestVitals', 'segments']);

        $result = $this->claude->structured(self::SYSTEM_PROMPT, $this->prompt($consultation), self::schema());

        return ['notes' => $result['data'], 'model' => $result['model']];
    }

    public function prompt(Consultation $consultation): string
    {
        $patient = $consultation->patient;
        $visit = $consultation->visit;
        $lines = [
            '<patient_context>',
            'Age: '.($patient->date_of_birth ? $patient->date_of_birth->age.' years' : 'unknown'),
            'Sex: '.($patient->gender?->value ?? 'unknown'),
            'Visit type: '.($visit?->type->value ?? 'outpatient').', appointment visit type: '.$consultation->appointment->visit_type->label(),
            'Chief complaint at triage: '.($visit?->chief_complaint ?: 'not recorded'),
            'Triage priority: '.($visit?->triage_priority?->value ?? 'not triaged'),
            'Vital signs: '.$this->vitals($visit?->latestVitals),
            '</patient_context>',
            '',
            '<transcript language="'.$consultation->language.'">',
            ...$consultation->segments->map(fn (ConsultationSegment $segment) => "[{$segment->sequence}".($segment->source === 'typed' ? ', typed by doctor' : '')."] {$segment->text}"),
            '</transcript>',
            '',
            'Write the consultation notes.',
        ];

        return implode("\n", $lines);
    }

    private function vitals(?VitalSign $vitals): string
    {
        if ($vitals === null) {
            return 'none recorded';
        }

        $parts = array_filter([
            $vitals->temperature_c !== null ? "temperature {$vitals->temperature_c} °C" : null,
            $vitals->pulse_bpm !== null ? "pulse {$vitals->pulse_bpm}/min" : null,
            $vitals->respiratory_rate !== null ? "respiratory rate {$vitals->respiratory_rate}/min" : null,
            $vitals->systolic_bp !== null ? "BP {$vitals->systolic_bp}/{$vitals->diastolic_bp} mmHg" : null,
            $vitals->spo2 !== null ? "SpO2 {$vitals->spo2}%".($vitals->on_supplemental_oxygen ? ' on oxygen' : '') : null,
            $vitals->weight_kg !== null ? "weight {$vitals->weight_kg} kg" : null,
            $vitals->bmi !== null ? "BMI {$vitals->bmi}" : null,
            $vitals->blood_glucose_mmol !== null ? "glucose {$vitals->blood_glucose_mmol} mmol/L" : null,
            $vitals->pain_score !== null ? "pain {$vitals->pain_score}/10" : null,
            $vitals->consciousness ? 'consciousness '.$vitals->consciousness->value : null,
            $vitals->early_warning_score !== null ? "NEWS2 {$vitals->early_warning_score} ({$vitals->warning_level?->value})" : null,
        ]);

        $flags = collect($vitals->flags ?? [])->pluck('message')->implode('; ');

        return implode(', ', $parts).($flags ? ". Flags: {$flags}" : '');
    }

    /**
     * JSON schema of the notes. Also used to validate the doctor's edits.
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $text = ['type' => 'string'];
        $nullableText = ['type' => ['string', 'null']];
        $list = ['type' => 'array', 'items' => ['type' => 'string']];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => self::FIELDS,
            'properties' => [
                'chief_complaint' => $text,
                'history_of_present_illness' => $text,
                'examination' => $text,
                'assessment' => $text,
                'diagnoses' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['description', 'icd10', 'certainty'],
                    'properties' => [
                        'description' => $text,
                        'icd10' => $nullableText,
                        'certainty' => ['type' => 'string', 'enum' => ['confirmed', 'provisional', 'differential']],
                    ],
                ]],
                'plan' => $text,
                'medications' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['name', 'dose', 'route', 'frequency', 'duration'],
                    'properties' => [
                        'name' => $text,
                        'dose' => $nullableText,
                        'route' => $nullableText,
                        'frequency' => $nullableText,
                        'duration' => $nullableText,
                    ],
                ]],
                'investigations' => $list,
                'follow_up' => $nullableText,
                'patient_advice' => $nullableText,
                'red_flags' => $list,
                'missing_information' => $list,
            ],
        ];
    }

    public const FIELDS = [
        'chief_complaint', 'history_of_present_illness', 'examination', 'assessment', 'diagnoses', 'plan',
        'medications', 'investigations', 'follow_up', 'patient_advice', 'red_flags', 'missing_information',
    ];

    /**
     * An empty note for doctors writing manually (AI off or nothing recorded).
     *
     * @return array<string, mixed>
     */
    public static function blank(): array
    {
        return [
            'chief_complaint' => '', 'history_of_present_illness' => '', 'examination' => '', 'assessment' => '',
            'diagnoses' => [], 'plan' => '', 'medications' => [], 'investigations' => [], 'follow_up' => null,
            'patient_advice' => null, 'red_flags' => [], 'missing_information' => [],
        ];
    }
}
