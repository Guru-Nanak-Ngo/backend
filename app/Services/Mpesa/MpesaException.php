<?php

namespace App\Services\Mpesa;

use RuntimeException;

/**
 * A Daraja call failed or M-Pesa is not configured. The message is safe to show to staff.
 */
class MpesaException extends RuntimeException {}
