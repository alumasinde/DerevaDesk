<?php

declare(strict_types=1);

namespace App\Core;

final class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public string $body = '',
        public int $status = 200,
        public array $headers = [],
    ) {
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public static function text(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /** @param array<mixed> $data */
    public static function json(array $data, int $status = 200): self
    {
        return new self((string) json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $status, ['Content-Type' => 'application/json']);
    }

    /** A CSV file download, never cached. */
    public static function csv(string $body, string $filename): self
    {
        return new self($body, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . str_replace(['"', "\r", "\n"], '', $filename) . '"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Redirect after a successful action. HTMX requests get HX-Location, so the
     * next page loads without a full reload and the URL bar updates.
     */
    public static function redirect(string $url, ?Request $request = null): self
    {
        if ($request !== null && $request->isHtmx()) {
            return new self('', 200, ['HX-Location' => (string) json_encode(['path' => $url, 'target' => 'body'], JSON_UNESCAPED_SLASHES)]);
        }
        return new self('', 303, ['Location' => $url]);
    }

    /** Full browser navigation, used when the whole layout must change (login, logout, expired session). */
    public static function hardRedirect(string $url, ?Request $request = null): self
    {
        if ($request !== null && $request->isHtmx()) {
            return new self('', 200, ['HX-Redirect' => $url]);
        }
        return new self('', 303, ['Location' => $url]);
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    /** Adds a toast for the HTMX client via HX-Trigger. */
    public function withToast(string $message, string $type = 'success'): self
    {
        $this->headers['HX-Trigger'] = (string) json_encode(['toast' => ['message' => $message, 'type' => $type]], JSON_UNESCAPED_SLASHES);
        return $this;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }
        echo $this->body;
    }
}
