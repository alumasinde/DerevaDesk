<?php

declare(strict_types=1);

namespace App\Support;

/** A response from an outside API (Daraja, the SMS provider). */
final class HttpResponse
{
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly ?string $error = null,
    ) {
    }

    public function ok(): bool
    {
        return $this->error === null && $this->status >= 200 && $this->status < 300;
    }

    /** @return array<mixed> the body as JSON, or [] when it is not JSON */
    public function json(): array
    {
        $data = json_decode($this->body, true);
        return is_array($data) ? $data : [];
    }
}
