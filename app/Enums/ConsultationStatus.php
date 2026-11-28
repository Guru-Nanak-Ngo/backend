<?php

namespace App\Enums;

/**
 * awaiting_consent → recording ⇄ paused → processing → draft_ready → signed
 * (failed: note generation failed, can be retried; cancelled: appointment cancelled)
 */
enum ConsultationStatus: string
{
    case AwaitingConsent = 'awaiting_consent';
    case Recording = 'recording';
    case Paused = 'paused';
    case Processing = 'processing';
    case DraftReady = 'draft_ready';
    case Failed = 'failed';
    case Signed = 'signed';
    case Cancelled = 'cancelled';

    /**
     * Still part of the doctor's live session (the take-notes app can join).
     */
    public function isLive(): bool
    {
        return in_array($this, [self::AwaitingConsent, self::Recording, self::Paused], true);
    }

    /**
     * @return list<self>
     */
    public static function joinable(): array
    {
        return [self::AwaitingConsent, self::Recording, self::Paused, self::Processing, self::DraftReady, self::Failed];
    }
}
