<?php

namespace Database\Seeders;

use App\Enums\AppointmentChannel;
use App\Enums\AppointmentStatus;
use App\Enums\ConsultationStatus;
use App\Enums\HospitalVisitType;
use App\Enums\RegistrationStatus;
use App\Models\Appointment;
use App\Models\AppointmentStatusChange;
use App\Models\Consultation;
use App\Models\Patient;
use App\Models\User;
use App\Models\Visit;
use App\Models\VitalSign;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Consultation test data (no AI calls): signed notes for past visits, a draft awaiting
 * review, and a live session for the demo doctor so the take-notes app has one to join.
 * Idempotent: skipped once any consultation exists.
 */
class ConsultationSeeder extends Seeder
{
    /**
     * @var list<array{transcript: list<string>, notes: array<string, mixed>}>
     */
    public const CASES = [
        [
            'transcript' => ['Habari, umekuja na shida gani leo?', 'Nina homa na koo linauma tangu juzi.', 'Any cough or difficulty breathing? No cough. Throat is red, tonsils mildly enlarged, no exudate.', 'This looks viral. Take paracetamol one gram three times a day for three days and plenty of fluids. Come back if it is not better in three days.'],
            'notes' => [
                'chief_complaint' => 'Fever and sore throat for 2 days', 'history_of_present_illness' => 'Fever and odynophagia since 2 days ago. No cough or breathing difficulty.',
                'examination' => 'Pharynx erythematous, tonsils mildly enlarged, no exudate.', 'assessment' => 'Acute pharyngitis, likely viral.',
                'diagnoses' => [['description' => 'Acute pharyngitis', 'icd10' => 'J02.9', 'certainty' => 'provisional']], 'plan' => 'Symptomatic management, oral fluids.',
                'medications' => [['name' => 'Paracetamol', 'dose' => '1 g', 'route' => 'oral', 'frequency' => 'three times daily', 'duration' => '3 days']],
                'investigations' => [], 'follow_up' => 'Review in 3 days if not improving.', 'patient_advice' => 'Drink plenty of fluids and rest.',
                'red_flags' => [], 'missing_information' => ['Temperature trend at home not documented'],
            ],
        ],
        [
            'transcript' => ['You are here for your blood pressure review. Have you been taking the amlodipine?', 'Yes, every morning, but I sometimes forget on weekends.', 'Today your pressure is 152 over 96. No headache or chest pain.', 'We will increase amlodipine to ten milligrams once daily and check kidney function. Reduce salt. See you in four weeks.'],
            'notes' => [
                'chief_complaint' => 'Hypertension follow-up', 'history_of_present_illness' => 'Known hypertensive on amlodipine 5 mg daily with occasional missed weekend doses. No headache or chest pain.',
                'examination' => 'BP 152/96 mmHg. No other examination documented.', 'assessment' => 'Hypertension, not at target; partial adherence.',
                'diagnoses' => [['description' => 'Essential hypertension', 'icd10' => 'I10', 'certainty' => 'confirmed']], 'plan' => 'Increase amlodipine, renal function test, lifestyle counselling.',
                'medications' => [['name' => 'Amlodipine', 'dose' => '10 mg', 'route' => 'oral', 'frequency' => 'once daily', 'duration' => null]],
                'investigations' => ['Urea, electrolytes and creatinine'], 'follow_up' => 'Review in 4 weeks.', 'patient_advice' => 'Take the tablet every day, including weekends; reduce salt.',
                'red_flags' => [], 'missing_information' => ['Weight and BMI not discussed'],
            ],
        ],
        [
            'transcript' => ['Mtoto ameharisha mara ngapi leo?', 'Mara tano tangu asubuhi, na anatapika kidogo.', 'He is alert, drinking eagerly, eyes slightly sunken, skin pinch goes back slowly.', 'Some dehydration. Give ORS after every loose stool and zinc tablets for ten days. Return immediately if he cannot drink or there is blood in the stool.'],
            'notes' => [
                'chief_complaint' => 'Diarrhoea and vomiting', 'history_of_present_illness' => 'Five loose stools since morning with some vomiting.',
                'examination' => 'Alert, drinking eagerly, slightly sunken eyes, slow skin pinch.', 'assessment' => 'Acute gastroenteritis with some dehydration.',
                'diagnoses' => [['description' => 'Acute gastroenteritis', 'icd10' => 'A09', 'certainty' => 'provisional']], 'plan' => 'Oral rehydration (Plan B), zinc supplementation.',
                'medications' => [['name' => 'Oral rehydration salts', 'dose' => null, 'route' => 'oral', 'frequency' => 'after every loose stool', 'duration' => null], ['name' => 'Zinc', 'dose' => null, 'route' => 'oral', 'frequency' => 'once daily', 'duration' => '10 days']],
                'investigations' => [], 'follow_up' => 'Return immediately if unable to drink or blood in stool.', 'patient_advice' => 'Give ORS after each loose stool and continue feeding.',
                'red_flags' => ['Dehydration in a child'], 'missing_information' => ['Weight not documented for zinc dosing'],
            ],
        ],
    ];

    public function run(): void
    {
        if (Consultation::query()->exists()) {
            return;
        }

        Appointment::withoutAuditing(fn () => Visit::withoutAuditing(fn () => VitalSign::withoutAuditing(function (): void {
            $this->seedSignedHistory();
            $this->seedLiveSessionForDemoDoctor();
        })));
    }

    private function seedSignedHistory(): void
    {
        Appointment::query()->with('practitioner')->where('status', AppointmentStatus::Completed)->orderBy('id')->limit(6)->get()
            ->values()
            ->each(function (Appointment $appointment, int $index): void {
                $case = self::CASES[$index % count(self::CASES)];
                $isDraft = $index === 5;

                $consultation = Consultation::query()->create([
                    'appointment_id' => $appointment->id,
                    'patient_id' => $appointment->patient_id,
                    'practitioner_id' => $appointment->practitioner_id,
                    'status' => $isDraft ? ConsultationStatus::DraftReady : ConsultationStatus::Signed,
                    'language' => 'sw-KE',
                    'consent_confirmed_at' => $appointment->start_at,
                    'consent_confirmed_by' => $appointment->practitioner->user_id,
                    'started_at' => $appointment->start_at,
                    'ended_at' => $appointment->start_at->addMinutes(18),
                    'draft_notes' => $case['notes'],
                    'final_notes' => $isDraft ? null : $case['notes'],
                    'ai_model' => 'claude-opus-5-5',
                    'ai_generated_at' => $appointment->start_at->addMinutes(19),
                    'signed_by' => $isDraft ? null : $appointment->practitioner->user_id,
                    'signed_at' => $isDraft ? null : $appointment->start_at->addMinutes(25),
                ]);

                foreach ($case['transcript'] as $sequence => $text) {
                    $consultation->segments()->create(['sequence' => $sequence, 'source' => 'audio', 'text' => $text, 'duration_ms' => 9500, 'confidence' => 0.9, 'received_at' => $appointment->start_at->addMinutes($sequence * 3)]);
                }
            });
    }

    /**
     * doctor@gurunanak.test has a triaged patient in consultation right now (awaiting consent).
     */
    private function seedLiveSessionForDemoDoctor(): void
    {
        $doctor = User::query()->where('email', 'doctor@gurunanak.test')->first();
        $practitioner = $doctor?->practitioner;
        $patient = Patient::query()->where('registration_status', RegistrationStatus::Registered)
            ->whereDoesntHave('visits', fn ($query) => $query->active())->orderBy('id')->first();

        if ($practitioner === null || $patient === null) {
            return;
        }

        $start = CarbonImmutable::now()->subMinutes(5)->startOfMinute();
        $appointment = Appointment::query()->create([
            'reference' => Appointment::generateReference(),
            'patient_id' => $patient->id,
            'department_id' => $practitioner->department_id,
            'practitioner_id' => $practitioner->id,
            'start_at' => $start,
            'end_at' => $start->addMinutes(30),
            'visit_type' => 'new',
            'channel' => AppointmentChannel::Staff,
            'status' => AppointmentStatus::InProgress,
            'approved_at' => $start->subDay(),
            'checked_in_at' => $start->subMinutes(20),
            'started_at' => $start,
            'queue_number' => 1,
            'payment_status' => 'not_required',
        ]);

        foreach ([['booked', null, 'approved'], ['checked_in', 'approved', 'checked_in'], ['started', 'checked_in', 'in_progress']] as [$event, $from, $to]) {
            AppointmentStatusChange::query()->create(['appointment_id' => $appointment->id, 'event' => $event, 'from_status' => $from, 'to_status' => $to, 'actor_type' => 'staff']);
        }

        $visit = Visit::query()->create([
            'patient_id' => $patient->id, 'appointment_id' => $appointment->id, 'type' => HospitalVisitType::Outpatient, 'status' => 'active',
            'department_id' => $practitioner->department_id, 'practitioner_id' => $practitioner->id, 'opened_at' => $start->subMinutes(20),
            'triage_status' => 'done', 'triage_priority' => 'urgent', 'suggested_priority' => 'urgent', 'chief_complaint' => 'Fever and sore throat',
            'triaged_at' => $start->subMinutes(10),
        ]);

        VitalSign::query()->create([
            'visit_id' => $visit->id, 'patient_id' => $patient->id, 'recorded_at' => $start->subMinutes(12),
            'temperature_c' => 38.6, 'pulse_bpm' => 104, 'respiratory_rate' => 20, 'systolic_bp' => 124, 'diastolic_bp' => 80, 'spo2' => 97,
            'consciousness' => 'alert', 'weight_kg' => 61, 'height_cm' => 162, 'bmi' => 23.2, 'early_warning_score' => 2, 'warning_level' => 'low',
            'flags' => [['field' => 'temperature_c', 'severity' => 'warning', 'message' => 'Fever (≥ 38 °C)'], ['field' => 'pulse_bpm', 'severity' => 'warning', 'message' => 'Tachycardia (> 100 bpm)']],
            'suggested_priority' => 'urgent',
        ]);

        Consultation::query()->create([
            'appointment_id' => $appointment->id, 'visit_id' => $visit->id, 'patient_id' => $patient->id, 'practitioner_id' => $practitioner->id,
            'status' => ConsultationStatus::AwaitingConsent, 'language' => 'en-KE', 'started_at' => $start,
        ]);
    }
}
