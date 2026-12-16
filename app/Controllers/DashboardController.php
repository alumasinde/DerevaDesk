<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\DashboardService;
use App\Services\SetupService;

/** The owner and branch manager dashboard: a shell whose blocks load on their own. */
final class DashboardController
{
    public function __construct(
        private readonly Page $page,
        private readonly View $view,
        private readonly DashboardService $dashboard,
        private readonly Auth $auth,
        private readonly SetupService $setup,
    ) {
    }

    private function denyInstructors(): bool
    {
        return !$this->auth->canAny('dashboard.view', 'dashboard.view_all_branches') && $this->auth->can('lessons.view_own');
    }

    public function show(Request $request): Response
    {
        // Instructors only have the own-lessons view: their home is the day's lessons.
        if ($this->denyInstructors()) {
            return $this->page->redirect($request, 'today');
        }
        $options = $this->dashboard->branchOptions();
        $branch = $request->string('branch');
        $selected = null;
        foreach ($options as $o) {
            if ((string) $o['value'] === $branch) {
                $selected = $o;
            }
        }
        return $this->page->render('dashboard/show.twig', [
            'blocks' => $this->dashboard->blocks(),
            'branchOptions' => $options,
            'branch' => $selected === null ? '' : (string) $selected['value'],
            'heading' => $selected['label'] ?? ($this->dashboard->scope() === null ? 'All branches' : (count($options) === 1 ? $options[0]['label'] : 'Your branches')),
            'nav' => 'dashboard',
            'setup' => $this->auth->can('settings.setup') && !$this->setup->finished() ? $this->setup->progress() : null,
        ], ['blocks' => 'dashboard/_blocks.twig']);
    }

    public function block(Request $request): Response
    {
        $name = (string) $request->route('block');
        if ($this->denyInstructors() || !in_array($name, $this->dashboard->blocks(), true)) {
            throw HttpException::notFound();
        }
        $branch = $request->string('branch');
        return Response::html($this->view->fragment('dashboard/blocks/' . $name . '.twig', [
            'data' => $this->dashboard->block($name, $branch),
            'branch' => $branch,
        ]));
    }
}
