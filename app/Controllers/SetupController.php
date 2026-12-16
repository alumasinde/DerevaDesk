<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\SetupService;

/** The set-up checklist a new school sees after sign-up. */
final class SetupController
{
    public function __construct(
        private readonly Page $page,
        private readonly SetupService $setup,
    ) {
    }

    public function show(Request $request): Response
    {
        return $this->page->render('setup/show.twig', $this->data());
    }

    public function courses(Request $request): Response
    {
        try {
            $made = $this->setup->addCourses($request->array('classes'), $request->array('price'), $request->array('lessons'));
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'setup/show.twig', $this->data(), $e);
        }
        return $this->page->redirect($request, 'setup.show', [], $made === 1 ? 'Course added.' : $made . ' courses added.');
    }

    public function finish(Request $request): Response
    {
        $this->setup->finish();
        return $this->page->redirect($request, 'school.dashboard', [], 'Set-up is done. You can open the checklist again from Settings.');
    }

    public function reopen(Request $request): Response
    {
        $this->setup->reopen();
        return $this->page->redirect($request, 'setup.show');
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        return [
            'steps' => $this->setup->steps(),
            'progress' => $this->setup->progress(),
            'finished' => $this->setup->finished(),
            'classes' => $this->setup->classes(),
            'nav' => 'settings',
        ];
    }
}
