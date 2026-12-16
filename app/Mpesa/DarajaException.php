<?php

declare(strict_types=1);

namespace App\Mpesa;

use RuntimeException;

/** A Daraja call that failed; the message is safe to show staff (no secrets). */
final class DarajaException extends RuntimeException
{
}
