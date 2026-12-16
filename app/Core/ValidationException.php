<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/** Thrown by services when input breaks a rule. Controllers show the errors inline with status 422. */
final class ValidationException extends RuntimeException
{
    /** @param array<string, string> $errors field => message ('_form' for form-wide) */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }

    public static function single(string $field, string $message): self
    {
        return new self([$field => $message]);
    }
}
