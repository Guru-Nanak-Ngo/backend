<?php

namespace App\Enums;

enum AuditEvent: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';
    case Restored = 'restored';
    case ForceDeleted = 'force_deleted';
    case Viewed = 'viewed';
    case Login = 'login';
    case LoginFailed = 'login_failed';
    case Logout = 'logout';
    case PasswordChanged = 'password_changed';
    case StatusChanged = 'status_changed';
    case RolesChanged = 'roles_changed';
    case PermissionsChanged = 'permissions_changed';
    case SettingsChanged = 'settings_changed';
    case AppointmentBooked = 'appointment_booked';
    case AppointmentApproved = 'appointment_approved';
    case AppointmentRejected = 'appointment_rejected';
    case AppointmentCancelled = 'appointment_cancelled';
    case AppointmentRescheduled = 'appointment_rescheduled';
    case AppointmentCheckedIn = 'appointment_checked_in';
    case AppointmentStarted = 'appointment_started';
    case AppointmentCompleted = 'appointment_completed';
    case AppointmentNoShow = 'appointment_no_show';
    case AppointmentExpired = 'appointment_expired';
    case AppointmentPaymentRequested = 'appointment_payment_requested';
    case AppointmentPaymentReceived = 'appointment_payment_received';
    case AppointmentPaymentFailed = 'appointment_payment_failed';
    case AppointmentPaymentWaived = 'appointment_payment_waived';
    case VisitOpened = 'visit_opened';
    case VisitCheckedOut = 'visit_checked_out';
    case TagsRegistered = 'tags_registered';
    case TagPaired = 'tag_paired';
    case TagReleased = 'tag_released';
    case TagStatusChanged = 'tag_status_changed';
    case TagScanned = 'tag_scanned';
    case ShaLookup = 'sha_lookup';
    case ShaVerified = 'sha_verified';
    case PatientRegistered = 'patient_registered';
    case PatientMerged = 'patient_merged';
    case TriageCompleted = 'triage_completed';
    case ConsultationStarted = 'consultation_started';
    case ConsultationConsent = 'consultation_consent';
    case ConsultationPaused = 'consultation_paused';
    case ConsultationResumed = 'consultation_resumed';
    case ConsultationStopped = 'consultation_stopped';
    case ConsultationNotesGenerated = 'consultation_notes_generated';
    case ConsultationNotesFailed = 'consultation_notes_failed';
    case ConsultationNotesEdited = 'consultation_notes_edited';
    case ConsultationSigned = 'consultation_signed';
    case ConsultationCancelled = 'consultation_cancelled';
    case LabOrdered = 'lab_ordered';
    case LabSampleCollected = 'lab_sample_collected';
    case LabResultsRecorded = 'lab_results_recorded';
    case LabOrderCancelled = 'lab_order_cancelled';
    case LabPatientVerified = 'lab_patient_verified';
    case AiAgentTokenGenerated = 'ai_agent_token_generated';
    case AiAgentTokenRevoked = 'ai_agent_token_revoked';
}
