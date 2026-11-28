<?php

namespace App\Services;

use App\Enums\ActorType;
use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use App\Enums\AuditEvent;
use App\Events\AppointmentStatusChanged;
use App\Exceptions\AppointmentException;
use App\Models\Appointment;
use App\Models\AppointmentStatusChange;
use App\Models\User;

/**
 * The single place appointment status changes happen: validates the transition,
 * saves, writes the timeline + audit log and fires AppointmentStatusChanged.
 */
class AppointmentStateMachine
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $attributes  extra columns to save with the change
     * @param  array<string, mixed>  $meta
     */
    public function transition(
        Appointment $appointment,
        AppointmentStatus $to,
        AppointmentEvent $event,
        ?User $actor,
        ActorType $actorType,
        ?string $reason = null,
        array $attributes = [],
        array $meta = [],
    ): Appointment {
        $from = $appointment->status;

        if ($from !== $to && ! $from->canTransitionTo($to)) {
            throw AppointmentException::rule(sprintf(
                'Cannot %s an appointment that is %s.',
                str_replace('_', ' ', $this->verb($event)),
                strtolower($from->label()),
            ));
        }

        Appointment::withoutAuditing(fn () => $appointment->fill(['status' => $to, ...$attributes])->save());

        return $this->record($appointment, $event, $from, $actor, $actorType, $reason, $meta);
    }

    /**
     * Timeline + audit entry without a status change validation (booking, payments).
     *
     * @param  array<string, mixed>  $meta
     */
    public function record(
        Appointment $appointment,
        AppointmentEvent $event,
        ?AppointmentStatus $from,
        ?User $actor,
        ActorType $actorType,
        ?string $reason = null,
        array $meta = [],
    ): Appointment {
        AppointmentStatusChange::query()->create([
            'appointment_id' => $appointment->id,
            'event' => $event,
            'from_status' => $from,
            'to_status' => $appointment->status,
            'actor_id' => $actor?->id,
            'actor_type' => $actorType,
            'reason' => $reason,
            'meta' => $meta ?: null,
        ]);

        $this->audit->log(
            AuditEvent::from('appointment_'.$event->value),
            $appointment,
            $from ? ['status' => $from->value] : null,
            array_filter(['status' => $appointment->status->value, 'reason' => $reason, ...$meta], fn ($value) => $value !== null),
            ['appointments', $actorType->value],
            $actor,
        );

        AppointmentStatusChanged::dispatch($appointment, $event, $from, $appointment->status, $reason);

        return $appointment;
    }

    private function verb(AppointmentEvent $event): string
    {
        return match ($event) {
            AppointmentEvent::Approved => 'approve',
            AppointmentEvent::Rejected => 'decline',
            AppointmentEvent::Cancelled => 'cancel',
            AppointmentEvent::Rescheduled => 'reschedule',
            AppointmentEvent::CheckedIn => 'check in',
            AppointmentEvent::Started => 'start',
            AppointmentEvent::Completed => 'complete',
            AppointmentEvent::NoShow => 'mark as no-show',
            AppointmentEvent::Expired => 'expire',
            default => 'update',
        };
    }
}
