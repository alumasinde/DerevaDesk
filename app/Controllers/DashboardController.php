<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Services\DashboardService;

final class DashboardController
{
    public function __construct(private readonly Page $page, private readonly DashboardService $dashboard, private readonly Auth $auth)
    {
    }

    public function show(Request $request): Response
    {
        // Instructors only have the own-lessons view: their home is the day's lessons.
        if (!$this->auth->canAny('dashboard.view', 'dashboard.view_all_branches') && $this->auth->can('lessons.view_own')) {
            return $this->page->redirect($request, 'today');
        }
        return $this->page->render('dashboard/show.twig', ['summary' => $this->dashboard->summary(), 'nav' => 'dashboard']);
    }
}
