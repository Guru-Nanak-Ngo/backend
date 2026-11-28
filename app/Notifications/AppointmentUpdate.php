<?php

namespace App\Notifications;

use App\Enums\AppointmentEvent;
use App\Models\Appointment;
use App\Services\Settings;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Patient-facing message for an appointment change (mail today; SMS channel can be added).
 */
class AppointmentUpdate extends Notification
{
    public function __construct(public Appointment $appointment, public AppointmentEvent $event, public ?string $reason = null) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $settings = app(Settings::class);
        $appointment = $this->appointment->loadMissing(['patient', 'practitioner.user', 'department']);
        $when = $appointment->start_at->format('l j F Y \a\t H:i');

        $message = (new MailMessage)
            ->subject($this->subject().' – '.$appointment->reference)
            ->greeting('Hello '.$appointment->patient->first_name.',')
            ->line($this->summary())
            ->line("Reference: **{$appointment->reference}**")
            ->line("When: {$when}")
            ->line("Where: {$appointment->department->name} with {$appointment->practitioner->displayName()}");

        if ($this->reason) {
            $message->line('Note: '.$this->reason);
        }

        if ($url = $settings->get('hospital.public_booking_url')) {
            $message->action('Manage your appointment', $url);
        }

        return $message->salutation('Regards, '.$settings->get('hospital.name'));
    }

    public function subject(): string
    {
        return match ($this->event) {
            AppointmentEvent::Booked => 'Appointment request received',
            AppointmentEvent::Approved => 'Appointment confirmed',
            AppointmentEvent::Rejected => 'Appointment request declined',
            AppointmentEvent::Cancelled => 'Appointment cancelled',
            AppointmentEvent::Rescheduled => 'Appointment rescheduled',
            AppointmentEvent::Expired => 'Appointment reservation expired',
            AppointmentEvent::PaymentReceived => 'Payment received',
            default => 'Appointment update',
        };
    }

    private function summary(): string
    {
        return match ($this->event) {
            AppointmentEvent::Booked => $this->appointment->status->value === 'approved'
                ? 'Your appointment is booked and confirmed.'
                : 'We have received your appointment request. You will be notified once it is confirmed.',
            AppointmentEvent::Approved => 'Your appointment has been confirmed. Please arrive 15 minutes early.',
            AppointmentEvent::Rejected => 'Unfortunately we could not confirm your appointment request.',
            AppointmentEvent::Cancelled => 'Your appointment has been cancelled.',
            AppointmentEvent::Rescheduled => 'Your appointment has been moved to a new time.',
            AppointmentEvent::Expired => 'Your reservation expired because payment was not completed.',
            AppointmentEvent::PaymentReceived => 'Thank you, we have received your payment.',
            default => 'Your appointment has been updated.',
        };
    }
}
