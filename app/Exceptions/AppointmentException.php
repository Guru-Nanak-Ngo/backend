<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A business rule stopped an appointment action. The message is shown to the user.
 */
class AppointmentException extends HttpException
{
    public static function rule(string $message): self
    {
        return new self(422, $message);
    }

    public static function conflict(string $message): self
    {
        return new self(409, $message);
    }
}
