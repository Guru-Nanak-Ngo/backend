<?php

namespace App\Services\Ai;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A Claude or speech call failed. The message is safe to show to staff.
 */
class AiException extends HttpException
{
    public static function notConfigured(string $what): self
    {
        return new self(422, "{$what} is not configured. An administrator must add it in Settings › AI.");
    }

    public static function upstream(string $message, int $status = 502): self
    {
        return new self($status, $message);
    }
}
