<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Immutable-ish HTTP request. Route parameters and values set by middleware
 * (school, user) live in attributes.
 */
final class Request
{
    /** @var array<string, mixed> */
    private array $attributes = [];

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, string> $headers lower-case names
     * @param array<string, string> $server
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $body = [],
        private readonly array $headers = [],
        public readonly array $server = [],
        public readonly string $rawBody = '',
    ) {
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with((string) $key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr((string) $key, 5)))] = (string) $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $body = $_POST;
        if ($method === 'POST' && isset($body['_method']) && in_array(strtoupper((string) $body['_method']), ['PUT', 'PATCH', 'DELETE'], true)) {
            $method = strtoupper((string) $body['_method']);
        }
        if (in_array($method, ['PUT', 'PATCH', 'DELETE'], true) && $body === []) {
            parse_str((string) file_get_contents('php://input'), $parsed);
            $body = $parsed;
        }
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
        // JSON bodies (Daraja callbacks) are kept raw, capped at 64 KB.
        $raw = '';
        if ($method === 'POST' && str_contains(strtolower($headers['content-type'] ?? ''), 'json')) {
            $raw = (string) file_get_contents('php://input', false, null, 0, 65536);
        }
        return new self($method, self::normalisePath($path), $_GET, $body, $headers, array_map('strval', array_filter($_SERVER, 'is_scalar')), $raw);
    }

    public static function normalisePath(string $path): string
    {
        $path = '/' . trim(rawurldecode($path), '/');
        return $path === '' ? '/' : $path;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function isHtmx(): bool
    {
        return $this->header('hx-request') === 'true';
    }

    /** The id of the element HTMX will swap into, if any. */
    public function htmxTarget(): ?string
    {
        return $this->isHtmx() ? $this->header('hx-target') : null;
    }

    public function isGet(): bool
    {
        return $this->method === 'GET' || $this->method === 'HEAD';
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    public function string(string $key, string $default = ''): string
    {
        $value = $this->input($key, $default);
        return is_scalar($value) ? trim((string) $value) : $default;
    }

    /** @return array<mixed> */
    public function array(string $key): array
    {
        $value = $this->input($key, []);
        return is_array($value) ? $value : [];
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->input($key);
        return is_numeric($value) ? (int) $value : $default;
    }

    public function ip(): string
    {
        return (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function userAgent(): string
    {
        return substr((string) $this->header('user-agent', ''), 0, 255);
    }

    public function withAttribute(string $key, mixed $value): self
    {
        $this->attributes[$key] = $value;
        return $this;
    }

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    /** @param array<string, string> $params */
    public function withRouteParams(array $params): self
    {
        return $this->withAttribute('route', $params);
    }

    public function route(string $key): string
    {
        return (string) (($this->attributes['route'] ?? [])[$key] ?? '');
    }

    public function routeInt(string $key): int
    {
        $value = $this->route($key);
        return ctype_digit($value) ? (int) $value : 0;
    }

    public function fullUrlPath(): string
    {
        $qs = http_build_query($this->query);
        return $this->path . ($qs !== '' ? '?' . $qs : '');
    }
}
