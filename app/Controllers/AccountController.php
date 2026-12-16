<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\AuthService;

final class AccountController
{
    public function __construct(private readonly Page $page, private readonly Auth $auth, private readonly AuthService $authService)
    {
    }

    public function editPassword(Request $request): Response
    {
        return $this->page->render('account/password.twig');
    }

    public function updatePassword(Request $request): Response
    {
        try {
            $this->authService->changePassword(
                (array) $this->auth->user(),
                (string) $request->input('current_password', ''),
                (string) $request->input('password', ''),
                (string) $request->input('password_confirmation', ''),
            );
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'account/password.twig', [], $e);
        }
        return $this->page->redirect($request, 'school.dashboard', [], 'Your password is changed.');
    }
}
