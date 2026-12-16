<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\DashboardService;

final class DashboardController
{
    public function __construct(private readonly Page $page, private readonly DashboardService $dashboard)
    {
    }

    public function show(Request $request): Response
    {
        return $this->page->render('dashboard/show.twig', ['summary' => $this->dashboard->summary(), 'nav' => 'dashboard']);
    }
}
