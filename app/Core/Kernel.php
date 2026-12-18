<?php

declare(strict_types=1);

namespace App\Core;

use App\Middleware\Middleware;
use Monolog\Logger;
use Throwable;
use Twig\Environment;

/**
 * Turns a Request into a Response: matches the route, runs the middleware
 * pipeline, calls the controller, and turns errors into the shared error pages.
 */
final class Kernel
{
    /** @var array<string, class-string<Middleware>> */
    private const ALIASES = [
        'auth' => \App\Middleware\Authenticate::class,
        'guest' => \App\Middleware\RedirectIfAuthenticated::class,
        'tenant' => \App\Middleware\ResolveTenant::class,
        'learner_tenant' => \App\Middleware\ResolveLearnerTenant::class,
        'public_tenant' => \App\Middleware\ResolvePublicTenant::class,
        'platform' => \App\Middleware\RequirePlatform::class,
        'can' => \App\Middleware\RequirePermission::class,
        'throttle' => \App\Middleware\RateLimit::class,
        'csrf' => \App\Middleware\VerifyCsrfToken::class,
    ];

    /** @var array<string, object> services replaced in tests (HTTP client, SMS sender) */
    private array $overrides = [];

    public function __construct(
        public readonly string $basePath,
        public readonly Config $config,
        public readonly Database $db,
        public readonly Router $router,
        public readonly Environment $twig,
        public readonly Logger $logger,
        public readonly LogContext $logContext,
    ) {
    }

    public static function create(string $basePath, ?Config $config = null, ?Database $db = null): self
    {
        $config ??= Config::load($basePath);
        date_default_timezone_set('UTC');
        $router = new Router();
        (require $basePath . '/config/routes.php')($router, $config);
        $logContext = new LogContext();
        return new self(
            $basePath,
            $config,
            $db ?? Database::fromConfig($config),
            $router,
            View::environment($config, $router, $basePath),
            Logging::create($config, $logContext, $basePath),
            $logContext,
        );
    }

    public function container(Request $request, Session $session): Container
    {
        $c = new Container();
        $c->set(Config::class, $this->config);
        $c->set(Database::class, $this->db);
        $c->set(Router::class, $this->router);
        $c->set(Environment::class, $this->twig);
        $c->set(Logger::class, $this->logger);
        $c->set(LogContext::class, $this->logContext);
        $c->set(Request::class, $request);
        $c->set(Session::class, $session);
        $c->set(Container::class, $c);
        $c->set(\App\Support\LocalTime::class, new \App\Support\LocalTime($this->config->identity()['timezone']));
        $c->factory(Encrypter::class, fn (): Encrypter => Encrypter::fromConfig($this->config));
        $c->factory(\App\Support\HttpClient::class, static fn (): \App\Support\HttpClient => new \App\Support\CurlHttpClient());
        $c->factory(\App\Sms\SmsSender::class, fn (Container $c): \App\Sms\SmsSender => match ($this->config->string('SMS_PROVIDER', 'log')) {
            'africastalking' => $c->get(\App\Sms\AfricasTalkingSender::class),
            default => $c->get(\App\Sms\LogSmsSender::class),
        });
        foreach ($this->overrides as $id => $instance) {
            $c->set($id, $instance);
        }
        return $c;
    }

    /** Replaces a service in every container this kernel builds (tests only); null removes it. */
    public function override(string $id, ?object $instance): void
    {
        if ($instance === null) {
            unset($this->overrides[$id]);
            return;
        }
        $this->overrides[$id] = $instance;
    }

    public function handle(Request $request, Session $session): Response
    {
        $this->logContext->reset();
        // "direct" means shared hosting with no reverse proxy: trust REMOTE_ADDR.
        $proxies = array_diff(array_map('trim', explode(',', $this->config->string('TRUSTED_PROXIES'))), ['direct', '']);
        $request->withTrustedProxies(array_values($proxies));
        $container = $this->container($request, $session);
        try {
            $response = $this->dispatch($request, $container);
        } catch (Throwable $e) {
            $response = $this->renderError($e, $request, $container);
        }
        $response->headers['X-Request-Ref'] = $this->logContext->reference;
        $this->addSecurityHeaders($response);
        return $response;
    }

    /**
     * Headers every response carries, whichever server is in front (Apache in Docker,
     * php -S locally). A controller that sets one of them keeps its own value.
     */
    private function addSecurityHeaders(Response $response): void
    {
        $defaults = [
            // No inline script anywhere: app.js and htmx come from this site. Inline style
            // attributes are still used by some templates, hence 'unsafe-inline' for styles.
            'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'",
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'same-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        ];
        if ($this->config->isProduction() && str_starts_with($this->config->string('APP_URL'), 'https://')) {
            $defaults['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
        // Signed-in pages hold learners' details: never keep them in a shared cache or the back-button cache.
        if (str_starts_with($response->headers['Content-Type'] ?? 'text/html', 'text/html')) {
            $defaults['Cache-Control'] = 'no-store, private';
        }
        $response->headers += $defaults;
    }

    private function dispatch(Request $request, Container $container): Response
    {
        $methodNotAllowed = false;
        $match = $this->router->match($request->method, $request->path, $methodNotAllowed);
        if (is_file($this->basePath . '/storage/maintenance') && !self::openInMaintenance($match['route']['name'] ?? null)) {
            throw new HttpException(503, '', ['Retry-After' => '120']);
        }
        if ($match === null) {
            throw $methodNotAllowed ? new HttpException(405) : HttpException::notFound();
        }
        $request->withRouteParams($match['params']);
        $request->withAttribute('route_name', $match['route']['name']);

        // Only the M-Pesa callback routes opt out of CSRF (marker `nocsrf`); they
        // check their own per-school token, IP allow list and payload shape instead.
        $middleware = $match['route']['middleware'];
        $skipCsrf = in_array('nocsrf', $middleware, true);
        $middleware = array_values(array_diff($middleware, ['nocsrf']));
        if (!$request->isGet() && !$skipCsrf) {
            array_unshift($middleware, 'csrf');
        }
        [$class, $method] = $match['route']['handler'];
        $core = static fn (Request $r): Response => $container->get($class)->{$method}($r);

        $pipeline = array_reduce(
            array_reverse($middleware),
            function (callable $next, string $spec) use ($container): callable {
                [$alias, $args] = array_pad(explode(':', $spec, 2), 2, '');
                $instance = $container->get(self::ALIASES[$alias]);
                $arguments = $args === '' ? [] : explode(',', $args);
                return static fn (Request $r): Response => $instance->handle($r, $next, ...$arguments);
            },
            $core,
        );
        return $pipeline($request);
    }

    /**
     * Maintenance mode (storage/maintenance, switched from the platform portal) closes the
     * school and learner pages. The platform portal, signing in and out, the M-Pesa callbacks
     * (so no payment is lost), /health and the status page stay open.
     */
    public static function openInMaintenance(?string $routeName): bool
    {
        if ($routeName === null) {
            return false;
        }
        return in_array($routeName, ['login', 'login.submit', 'login.demo', 'logout', 'health', 'status', 'status.json', 'legal.terms', 'legal.privacy'], true)
            || str_starts_with($routeName, 'platform.')
            || str_starts_with($routeName, 'hooks.');
    }

    public function renderError(Throwable $e, Request $request, Container $container): Response
    {
        $status = 500;
        $headers = [];
        $message = null;
        if ($e instanceof HttpException) {
            $status = $e->status;
            $headers = $e->headers;
            $message = $e->getMessage() !== '' ? $e->getMessage() : null;
        } elseif ($e instanceof ValidationException) {
            $status = 422;
            $message = implode(' ', $e->errors);
        }

        if ($status === 503) {
            // An expected state (maintenance), not an app failure: keep it out of ERROR.
            $this->logger->info("HTTP {$status}", ['path' => $request->path]);
        } elseif ($status >= 500) {
            $this->logger->error($e->getMessage(), ['exception' => $e, 'path' => $request->path]);
        } elseif ($status !== 404) {
            $this->logger->info("HTTP {$status}", ['path' => $request->path]);
        }

        $messages = [
            403 => "You don't have access to this page.",
            404 => "We couldn't find that page.",
            405 => "That page can't be used that way. Go back and try again.",
            419 => 'This form expired. Reload the page and try again.',
            422 => 'Some details need fixing.',
            429 => 'Too many tries. Wait a minute and try again.',
            500 => 'Something went wrong on our side.',
            503 => $this->config->identity()['name'] . ' is being updated and will be back shortly.',
        ];
        $template = in_array($status, [403, 404, 419, 429, 500, 503], true) ? $status : ($status >= 500 ? 500 : 404);
        $text = $message ?? $messages[$status] ?? $messages[$template];

        if ($request->isHtmx()) {
            $toast = $status >= 500 ? $text . ' Reference: ' . $this->logContext->reference : $text;
            $response = Response::text($toast, $status);
            $response->headers['X-Toast'] = rawurlencode($toast);
            return $this->withHeaders($response, $headers);
        }

        try {
            $body = $container->get(View::class)->render("errors/{$template}.twig", [
                'status' => $status,
                'message' => $text,
                'reference' => $this->logContext->reference,
                'debug' => $this->config->debug() && $status >= 500 ? (string) $e : null,
            ]);
        } catch (Throwable $renderError) {
            $this->logger->critical('Error page failed: ' . $renderError->getMessage());
            $body = htmlspecialchars($text . ' Reference: ' . $this->logContext->reference);
        }
        return $this->withHeaders(Response::html($body, $status), $headers);
    }

    /** @param array<string, string> $headers */
    private function withHeaders(Response $response, array $headers): Response
    {
        foreach ($headers as $name => $value) {
            $response->headers[$name] = $value;
        }
        return $response;
    }
}
