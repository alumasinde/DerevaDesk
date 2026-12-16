<?php

declare(strict_types=1);

namespace App\Core;

/** Values added to every log line of the current request: reference code, school and user. */
final class LogContext
{
    public string $reference = '';
    public ?int $schoolId = null;
    public ?int $userId = null;

    public function reset(): void
    {
        $this->reference = strtoupper(bin2hex(random_bytes(4)));
        $this->schoolId = null;
        $this->userId = null;
    }
}
