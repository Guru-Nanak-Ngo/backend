<?php

namespace App\Actions\Patients;

use App\Enums\AuditEvent;
use App\Enums\VisitStatus;
use App\Exceptions\AppointmentException;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\PatientCoverage;
use App\Models\Payment;
use App\Models\TagAssignment;
use App\Models\User;
use App\Models\Visit;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Folds a provisional duplicate into the patient's existing record.
 * Everything clinical and financial moves to the target; the duplicate is archived
 * with a link to the record it was merged into.
 */
class MergePatient
{
    /**
     * Contact details copied to the target only when the target has none.
     */
    private const FILLABLE_GAPS = ['email', 'address', 'next_of_kin_name', 'next_of_kin_phone', 'next_of_kin_relationship', 'county', 'sub_county', 'occupation'];

    public function __construct(private AuditLogger $audit) {}

    public function handle(Patient $source, Patient $target, User $actor): Patient
    {
        if ($source->is($target)) {
            throw AppointmentException::rule('A patient cannot be merged into itself.');
        }

        if ($source->isRegistered()) {
            throw AppointmentException::rule('Only provisional records can be merged into another patient.');
        }

        if ($target->trashed() || $target->merged_into_id !== null) {
            throw AppointmentException::rule('The target record is archived. Choose the patient\'s active record.');
        }

        return DB::transaction(function () use ($source, $target, $actor): Patient {
            $activeVisits = Visit::query()->whereIn('patient_id', [$source->id, $target->id])->where('status', VisitStatus::Active)->distinct()->pluck('patient_id');

            if ($activeVisits->count() > 1) {
                throw AppointmentException::conflict('Both records have an active visit. Check one of them out before merging.');
            }

            $moved = [
                'appointments' => Appointment::query()->where('patient_id', $source->id)->update(['patient_id' => $target->id]),
                'visits' => Visit::query()->where('patient_id', $source->id)->update(['patient_id' => $target->id]),
                'tag_assignments' => TagAssignment::query()->where('patient_id', $source->id)->update(['patient_id' => $target->id]),
                'payments' => Payment::query()->where('patient_id', $source->id)->update(['patient_id' => $target->id]),
            ];

            $targetProviders = $target->coverages()->pluck('provider');
            PatientCoverage::query()->where('patient_id', $source->id)->whereIn('provider', $targetProviders)->delete();
            $moved['coverages'] = PatientCoverage::query()->where('patient_id', $source->id)->update(['patient_id' => $target->id]);

            $gaps = collect(self::FILLABLE_GAPS)
                ->filter(fn (string $field) => blank($target->{$field}) && filled($source->{$field}))
                ->mapWithKeys(fn (string $field) => [$field => $source->{$field}])
                ->all();

            $userId = $target->user_id === null ? $source->user_id : null;

            Patient::withoutAuditing(function () use ($source, $target, $gaps, $userId): void {
                $source->update(['merged_into_id' => $target->id, 'user_id' => null]);
                $source->delete();
                $target->update([...$gaps, ...($userId ? ['user_id' => $userId] : [])]);
            });

            $this->audit->log(AuditEvent::PatientMerged, $source, null, ['merged_into' => $target->patient_no, ...$moved], ['registration'], $actor);
            $this->audit->log(AuditEvent::PatientMerged, $target, null, array_filter(['merged_from' => $source->patient_no, 'filled' => array_keys($gaps) ?: null, ...$moved]), ['registration'], $actor);

            return $target->refresh();
        });
    }
}
