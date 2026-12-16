<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/** An error that maps to one of the shared error pages (403, 404, 419, 429, 503). */
class HttpException extends RuntimeException
{
    public function __construct(public readonly int $status, string $message = '', public readonly array $headers = [])
    {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self(404);
    }

    public static function forbidden(): self
    {
        return new self(403);
    }
}
