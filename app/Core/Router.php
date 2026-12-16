<?php

declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;

/**
 * Regex router with named routes. Paths use {name} placeholders; {id} and
 * names ending in Id match digits, everything else matches one path segment.
 */
final class Router
{
    /** @var list<array{method: string, regex: string, pattern: string, handler: array{0: class-string, 1: string}, middleware: list<string>, name: ?string}> */
    private array $routes = [];

    /** @var array<string, string> name => pattern */
    private array $names = [];

    /** @var list<string> */
    private array $groupMiddleware = [];

    private string $groupPrefix = '';

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function add(string $method, string $pattern, array $handler, ?string $name = null, array $middleware = []): self
    {
        $pattern = $this->groupPrefix . $pattern;
        $pattern = $pattern === '' ? '/' : $pattern;
        $this->routes[] = [
            'method' => strtoupper($method),
            'regex' => self::compile($pattern),
            'pattern' => $pattern,
            'handler' => $handler,
            'middleware' => array_values(array_merge($this->groupMiddleware, $middleware)),
            'name' => $name,
        ];
        if ($name !== null) {
            if (isset($this->names[$name])) {
                throw new InvalidArgumentException("Route name {$name} is already used.");
            }
            $this->names[$name] = $pattern;
        }
        return $this;
    }

    /** @param array{0: class-string, 1: string} $handler @param list<string> $middleware */
    public function get(string $pattern, array $handler, ?string $name = null, array $middleware = []): self
    {
        return $this->add('GET', $pattern, $handler, $name, $middleware);
    }

    /** @param array{0: class-string, 1: string} $handler @param list<string> $middleware */
    public function post(string $pattern, array $handler, ?string $name = null, array $middleware = []): self
    {
        return $this->add('POST', $pattern, $handler, $name, $middleware);
    }

    /** @param list<string> $middleware */
    public function group(string $prefix, array $middleware, callable $routes): void
    {
        [$prevPrefix, $prevMiddleware] = [$this->groupPrefix, $this->groupMiddleware];
        $this->groupPrefix .= $prefix;
        $this->groupMiddleware = array_merge($this->groupMiddleware, $middleware);
        $routes($this);
        [$this->groupPrefix, $this->groupMiddleware] = [$prevPrefix, $prevMiddleware];
    }

    /**
     * @return array{route: array{method: string, regex: string, pattern: string, handler: array{0: class-string, 1: string}, middleware: list<string>, name: ?string}, params: array<string, string>}|null
     */
    public function match(string $method, string $path, bool &$methodNotAllowed = false): ?array
    {
        $method = $method === 'HEAD' ? 'GET' : $method;
        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $m) !== 1) {
                continue;
            }
            if ($route['method'] !== $method) {
                $methodNotAllowed = true;
                continue;
            }
            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            return ['route' => $route, 'params' => array_map('strval', $params)];
        }
        return null;
    }

    /** @param array<string, scalar|null> $params */
    public function url(string $name, array $params = []): string
    {
        if (!isset($this->names[$name])) {
            throw new InvalidArgumentException("Unknown route {$name}.");
        }
        $query = $params;
        $path = preg_replace_callback('/\{(\w+)\}/', static function (array $m) use (&$query, $name): string {
            if (!array_key_exists($m[1], $query)) {
                throw new InvalidArgumentException("Route {$name} needs parameter {$m[1]}.");
            }
            $value = rawurlencode((string) $query[$m[1]]);
            unset($query[$m[1]]);
            return $value;
        }, $this->names[$name]);
        $query = array_filter($query, static fn ($v): bool => $v !== null && $v !== '');
        return $path . ($query !== [] ? '?' . http_build_query($query) : '');
    }

    public function has(string $name): bool
    {
        return isset($this->names[$name]);
    }

    private static function compile(string $pattern): string
    {
        $regex = preg_replace_callback('/\{(\w+)\}/', static function (array $m): string {
            $isNumeric = $m[1] === 'id' || str_ends_with($m[1], 'Id');
            // {token}: a long secret in a URL (hooks, learner links); everything else is a slug.
            $pattern = match (true) {
                $isNumeric => '[1-9][0-9]{0,9}',
                $m[1] === 'token' => '[A-Za-z0-9_-]{16,128}',
                default => '[a-z0-9][a-z0-9-]{0,62}',
            };
            return '(?P<' . $m[1] . '>' . $pattern . ')';
        }, str_replace('/', '\/', $pattern));
        return '/^' . $regex . '$/';
    }
}
