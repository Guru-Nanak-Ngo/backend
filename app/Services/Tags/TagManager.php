<?php

namespace App\Services\Tags;

use App\Enums\AuditEvent;
use App\Enums\TagReleaseReason;
use App\Enums\TagStatus;
use App\Exceptions\AppointmentException;
use App\Models\Patient;
use App\Models\PatientTag;
use App\Models\TagAssignment;
use App\Models\User;
use App\Models\Visit;
use App\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Registering, pairing and releasing identification tags.
 */
class TagManager
{
    public const MAX_BATCH = 200;

    public function __construct(private AuditLogger $audit, private TagResolver $resolver) {}

    /**
     * Create printable QR tags.
     *
     * @return Collection<int, PatientTag>
     */
    public function generate(int $count, ?string $label, User $actor): Collection
    {
        $count = max(1, min(self::MAX_BATCH, $count));

        $tags = DB::transaction(fn () => collect(range(1, $count))->map(fn () => PatientTag::query()->create([
            'label' => $label,
            'status' => TagStatus::Available,
            'registered_by' => $actor->id,
        ])->refresh()));

        $this->audit->log(AuditEvent::TagsRegistered, null, null, [
            'count' => $count,
            'label' => $label,
            'from' => $tags->first()->code,
            'to' => $tags->last()->code,
        ], ['tags'], $actor);

        return $tags;
    }

    public function register(?string $rfidUid, ?string $label, User $actor): PatientTag
    {
        $tag = PatientTag::query()->create([
            'rfid_uid' => $rfidUid === null ? null : $this->resolver->normalizeUid($rfidUid),
            'label' => $label,
            'status' => TagStatus::Available,
            'registered_by' => $actor->id,
        ])->refresh();

        $this->audit->log(AuditEvent::TagsRegistered, $tag, null, array_filter(['code' => $tag->code, 'rfid' => $tag->rfid_uid !== null, 'label' => $label]), ['tags'], $actor);

        return $tag;
    }

    /**
     * Pair a tag to a patient's visit.
     */
    public function pair(PatientTag $tag, Patient $patient, Visit $visit, User $actor, bool $replace = false): TagAssignment
    {
        return DB::transaction(function () use ($tag, $patient, $visit, $actor, $replace): TagAssignment {
            $tag = PatientTag::query()->whereKey($tag->id)->lockForUpdate()->first();
            Patient::query()->whereKey($patient->id)->lockForUpdate()->first();

            if (! $tag->isPairable()) {
                throw AppointmentException::rule("This tag is marked {$tag->status->value} and cannot be paired.");
            }

            if (! $visit->isActive() || $visit->patient_id !== $patient->id) {
                throw AppointmentException::rule('The visit must be an active visit of this patient.');
            }

            $current = $tag->currentAssignment;

            if ($current?->isActive()) {
                if ($current->patient_id === $patient->id) {
                    return $current;
                }

                throw AppointmentException::conflict("This tag is already paired to {$current->patient->patient_no}. Release it first.");
            }

            $existing = TagAssignment::query()->active()->where('patient_id', $patient->id)->with('tag')->first();

            if ($existing) {
                if (! $replace) {
                    throw AppointmentException::conflict("This patient already wears tag {$existing->tag->code}. Send replace=true to swap it.");
                }

                $this->releaseAssignment($existing, $actor, TagReleaseReason::Replaced, "Replaced by {$tag->code}");
            }

            $assignment = TagAssignment::query()->create([
                'patient_tag_id' => $tag->id,
                'patient_id' => $patient->id,
                'visit_id' => $visit->id,
                'assigned_by' => $actor->id,
                'assigned_at' => now(),
            ]);

            $tag->update(['status' => TagStatus::Assigned, 'current_assignment_id' => $assignment->id]);

            $this->audit->log(AuditEvent::TagPaired, $patient, null, [
                'tag' => $tag->code,
                'visit' => $visit->visit_no,
                'replaced' => $existing?->tag->code,
            ], ['tags'], $actor);

            return $assignment;
        });
    }

    public function release(PatientTag $tag, ?User $actor, TagReleaseReason $reason = TagReleaseReason::Manual, ?string $note = null): TagAssignment
    {
        return DB::transaction(function () use ($tag, $actor, $reason, $note): TagAssignment {
            $tag = PatientTag::query()->whereKey($tag->id)->lockForUpdate()->first();
            $assignment = $tag->currentAssignment;

            if (! $assignment?->isActive()) {
                throw AppointmentException::rule('This tag is not paired to a patient.');
            }

            return $this->releaseAssignment($assignment, $actor, $reason, $note);
        });
    }

    /**
     * Release every tag paired to a visit (checkout).
     */
    public function releaseForVisit(Visit $visit, ?User $actor): int
    {
        $assignments = TagAssignment::query()->active()->where('visit_id', $visit->id)->with('tag')->lockForUpdate()->get();

        foreach ($assignments as $assignment) {
            $this->releaseAssignment($assignment, $actor, TagReleaseReason::Checkout, "Visit {$visit->visit_no} checked out");
        }

        return $assignments->count();
    }

    public function markLost(PatientTag $tag, User $actor, ?string $note = null): PatientTag
    {
        return $this->takeOutOfService($tag, $actor, TagStatus::Lost, TagReleaseReason::Lost, $note);
    }

    public function retire(PatientTag $tag, User $actor, ?string $note = null): PatientTag
    {
        return $this->takeOutOfService($tag, $actor, TagStatus::Retired, TagReleaseReason::Retired, $note);
    }

    private function takeOutOfService(PatientTag $tag, User $actor, TagStatus $status, TagReleaseReason $reason, ?string $note): PatientTag
    {
        return DB::transaction(function () use ($tag, $actor, $status, $reason, $note): PatientTag {
            $tag = PatientTag::query()->whereKey($tag->id)->lockForUpdate()->first();

            if ($tag->currentAssignment?->isActive()) {
                $this->releaseAssignment($tag->currentAssignment, $actor, $reason, $note);
            }

            $tag->update(['status' => $status, 'lost_at' => $status === TagStatus::Lost ? now() : $tag->lost_at]);

            $this->audit->log(AuditEvent::TagStatusChanged, null, null, array_filter(['tag' => $tag->code, 'status' => $status->value, 'note' => $note]), ['tags'], $actor);

            return $tag->refresh();
        });
    }

    private function releaseAssignment(TagAssignment $assignment, ?User $actor, TagReleaseReason $reason, ?string $note): TagAssignment
    {
        $assignment->update([
            'released_by' => $actor?->id,
            'released_at' => now(),
            'release_reason' => $reason,
            'release_note' => $note,
        ]);

        $tag = $assignment->tag;
        $tag->update([
            'status' => $tag->status === TagStatus::Assigned ? TagStatus::Available : $tag->status,
            'current_assignment_id' => null,
        ]);

        $this->audit->log(AuditEvent::TagReleased, $assignment->patient, null, array_filter([
            'tag' => $tag->code,
            'reason' => $reason->value,
            'note' => $note,
        ]), ['tags'], $actor);

        return $assignment->refresh();
    }
}
