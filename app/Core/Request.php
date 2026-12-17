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

    /** @var list<string> proxy addresses or CIDR ranges whose X-Forwarded-For is believed */
    private array $trustedProxies = [];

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
        public readonly array $files = [],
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
        return new self($method, self::normalisePath($path), $_GET, $body, $headers, array_map('strval', array_filter($_SERVER, 'is_scalar')), $raw, self::normaliseFiles($_FILES));
    }

    public static function normalisePath(string $path): string
    {
        $path = '/' . trim(rawurldecode($path), '/');
        return $path === '' ? '/' : $path;
    }

    /**
     * Flattens PHP's nested $_FILES shape into a plain list of
     * `name => list<array{name,type,tmp_name,error,size}>`.
     *
     * @param array<string, mixed> $files
     * @return array<string, list<array<string, mixed>>>
     */
    public static function normaliseFiles(array $files): array
    {
        $out = [];
        foreach ($files as $name => $spec) {
            if (!is_array($spec)) {
                continue;
            }
            if (is_array($spec['name'] ?? null)) {
                foreach ($spec['name'] as $i => $n) {
                    $out[$name][] = [
                        'name' => (string) $n,
                        'type' => (string) ($spec['type'][$i] ?? ''),
                        'tmp_name' => (string) ($spec['tmp_name'][$i] ?? ''),
                        'error' => (int) ($spec['error'][$i] ?? UPLOAD_ERR_NO_FILE),
                        'size' => (int) ($spec['size'][$i] ?? 0),
                    ];
                }
            } else {
                $out[$name][] = [
                    'name' => (string) ($spec['name'] ?? ''),
                    'type' => (string) ($spec['type'] ?? ''),
                    'tmp_name' => (string) ($spec['tmp_name'] ?? ''),
                    'error' => (int) ($spec['error'] ?? UPLOAD_ERR_NO_FILE),
                    'size' => (int) ($spec['size'] ?? 0),
                ];
            }
        }
        return $out;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    /** A cookie from the Cookie header, or null. Only for harmless display choices; the session has its own handling. */
    public function cookie(string $name): ?string
    {
        foreach (explode(';', $this->headers['cookie'] ?? '') as $pair) {
            $parts = explode('=', trim($pair), 2);
            if (count($parts) === 2 && $parts[0] === $name) {
                return rawurldecode($parts[1]);
            }
        }
        return null;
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

    /**
     * The client's address. Behind a reverse proxy REMOTE_ADDR is the proxy, so
     * X-Forwarded-For is read, but only when the request came from a proxy listed
     * in TRUSTED_PROXIES; otherwise anyone could pick their own address and walk
     * round every rate limit.
     */
    public function ip(): string
    {
        $remote = (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
        if ($this->trustedProxies === [] || !$this->isTrustedProxy($remote)) {
            return $remote;
        }
        $chain = array_map('trim', explode(',', (string) $this->header('x-forwarded-for', '')));
        // Read right to left: the right-most entries were added by our own proxies.
        for ($i = count($chain) - 1; $i >= 0; $i--) {
            $candidate = $chain[$i];
            if (filter_var($candidate, FILTER_VALIDATE_IP) === false) {
                break;
            }
            if (!$this->isTrustedProxy($candidate)) {
                return $candidate;
            }
        }
        return $remote;
    }

    /** @param list<string> $proxies addresses or CIDR ranges */
    public function withTrustedProxies(array $proxies): self
    {
        $this->trustedProxies = array_values(array_filter(array_map('trim', $proxies), static fn (string $p): bool => $p !== ''));
        return $this;
    }

    private function isTrustedProxy(string $ip): bool
    {
        foreach ($this->trustedProxies as $proxy) {
            if (self::ipInRange($ip, $proxy)) {
                return true;
            }
        }
        return false;
    }

    /** True when $ip equals $range, or falls inside it when $range is a CIDR block. */
    public static function ipInRange(string $ip, string $range): bool
    {
        [$subnet, $bits] = array_pad(explode('/', $range, 2), 2, null);
        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton((string) $subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }
        $max = strlen($ipBin) * 8;
        $bits = $bits === null ? $max : (ctype_digit($bits) ? (int) $bits : -1);
        if ($bits < 0 || $bits > $max) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($ipBin[$bytes]) & $mask) === (ord($subnetBin[$bytes]) & $mask);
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
