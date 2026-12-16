<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Core\View;

/**
 * Shared helpers for controllers: school-aware URLs, redirects with a toast,
 * and re-showing a form with its errors (422) after a failed save.
 */
final class Page
{
    public function __construct(
        private readonly View $view,
        private readonly Router $router,
        private readonly Session $session,
        private readonly TenantContext $tenant,
    ) {
    }

    /** @param array<string, scalar|null> $params school slug added when in a school */
    public function url(string $name, array $params = []): string
    {
        if ($this->tenant->has()) {
            $params += ['school' => $this->tenant->slug()];
        }
        return $this->router->url($name, $params);
    }

    /** @param array<string, scalar|null> $params */
    public function redirect(Request $request, string $name, array $params = [], ?string $flash = null, string $type = 'success'): Response
    {
        if ($flash !== null) {
            $this->session->flash($flash, $type);
        }
        return Response::redirect($this->url($name, $params), $request);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $fragments
     */
    public function render(string $template, array $data = [], array $fragments = [], int $status = 200): Response
    {
        return $this->view->page($template, $data, $fragments, $status);
    }

    /**
     * The form again with errors and what they typed, status 422.
     *
     * @param array<string, mixed> $data
     */
    public function invalid(Request $request, string $template, array $data, ValidationException $e): Response
    {
        $old = $request->body;
        unset($old['_token'], $old['password'], $old['password_confirmation'], $old['current_password']);
        return $this->view->page($template, ['errors' => $e->errors, 'old' => $old] + $data, [], 422);
    }
}
