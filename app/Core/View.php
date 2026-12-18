<?php

declare(strict_types=1);

namespace App\Core;

use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/** Renders Twig pages and HTMX fragments with the request context every layout needs. */
final class View
{
    public function __construct(
        private readonly Environment $twig,
        private readonly Request $request,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Auth $auth,
        private readonly TenantContext $tenant,
        private readonly Config $config,
    ) {
    }

    public static function environment(Config $config, Router $router, string $basePath): Environment
    {
        $twig = new Environment(new FilesystemLoader($basePath . '/resources/views'), [
            'cache' => $config->isProduction() ? $basePath . '/storage/cache/twig' : false,
            'strict_variables' => !$config->isProduction(),
            'autoescape' => 'html',
        ]);
        $identity = $config->identity();
        $twig->addExtension(new TwigExtension($router, $basePath . '/public', $identity['timezone'], $identity['currency']));
        $twig->addGlobal('app', $identity);
        return $twig;
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = []): string
    {
        return $this->twig->render($template, $data + $this->context(true));
    }

    /** @param array<string, mixed> $data */
    public function fragment(string $template, array $data = []): string
    {
        return $this->twig->render($template, $data + $this->context(false));
    }

    /**
     * Full page, or only the fragment when HTMX targets the fragment's container.
     *
     * @param array<string, mixed> $data
     * @param array<string, string> $fragments target id => fragment template
     */
    public function page(string $template, array $data = [], array $fragments = [], int $status = 200): Response
    {
        $target = $this->request->htmxTarget();
        if ($target !== null && isset($fragments[$target])) {
            return Response::html($this->fragment($fragments[$target], $data), $status);
        }
        return Response::html($this->render($template, $data), $status)->withHeader('Vary', 'HX-Request, HX-Target');
    }

    /** @return array<string, mixed> */
    private function context(bool $withFlashes): array
    {
        return [
            'request' => $this->request,
            'query' => $this->request->query,
            'csrf_token' => $this->csrf->token(),
            'flashes' => $withFlashes ? $this->session->takeFlashes() : [],
            'auth' => $this->auth,
            'user' => $this->auth->user(),
            // Demo box (APP_DEMO=1): one-tap role sign-in on the login page, password changes off.
            'demo' => $this->config->bool('APP_DEMO'),
            'school' => $this->tenant->has() ? $this->tenant->school() : null,
            // The free-trial banner shows once per login, on the first page drawn in the session.
            'trial_banner' => $this->consumeTrialBanner($withFlashes),
            // The side menu's desktop state and collapsed groups, kept in cookies so the page is drawn right the first time.
            'nav_collapsed' => $this->request->cookie('dd_nav') === 'collapsed',
            'nav_groups_closed' => array_values(array_filter(explode(',', (string) $this->request->cookie('dd_navgroups')))),
            'errors' => [],
            'old' => [],
        ];
    }

    /** True on the first full page of a session only; fragment renders never consume the flag. */
    private function consumeTrialBanner(bool $consume): bool
    {
        if (!$consume || $this->session->get('trial_banner_seen')) {
            return false;
        }
        $school = $this->tenant->has() ? $this->tenant->school() : null;
        if ($school === null || ($school['status_code'] ?? '') !== 'trial' || empty($school['trial_ends_on'])) {
            return false;
        }
        $this->session->set('trial_banner_seen', true);
        return true;
    }
}
