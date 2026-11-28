<?php

namespace App\Services\Sha;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * SHA verification failed. The message is safe to show to reception staff.
 */
class ShaException extends HttpException
{
    public static function notFound(string $documentLabel): self
    {
        return new self(404, "No SHA member was found with this {$documentLabel}. Register the patient manually.");
    }

    public static function unavailable(): self
    {
        return new self(503, 'SHA is unreachable right now. Register the patient manually and verify SHA later.');
    }

    public static function expired(): self
    {
        return new self(422, 'This SHA verification has expired. Start the lookup again.');
    }

    public static function wrongCode(int $attemptsLeft): self
    {
        return new self(422, $attemptsLeft > 0
            ? "Incorrect code. {$attemptsLeft} attempt(s) left."
            : 'Too many incorrect codes. Start the lookup again.');
    }
}
