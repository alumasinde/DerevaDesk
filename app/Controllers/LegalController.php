<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Services\AuditService;
use App\Services\LegalService;

/** The public terms of service and privacy policy pages, open to anyone, and accepting a newer version. */
final class LegalController
{
    public function __construct(
        private readonly Page $page,
        private readonly LegalService $legal,
        private readonly Auth $auth,
        private readonly TenantContext $tenant,
        private readonly AuditService $audit,
    ) {
    }

    public function terms(Request $request): Response
    {
        return $this->show('legal/terms.twig');
    }

    public function privacy(Request $request): Response
    {
        return $this->show('legal/privacy.twig');
    }

    private function show(string $template): Response
    {
        return $this->page->render($template, ['values' => $this->legal->values(), 'missing' => $this->legal->missing()])
            ->withHeader('Cache-Control', 'no-cache, private');
    }

    /** Inside a school: the newer versions to accept, with links to read them. */
    public function showAccept(Request $request): Response
    {
        return $this->page->render('legal/accept.twig', ['versions' => $this->legal->versions(), 'pending' => $this->legal->needsAcceptance($this->tenant->schoolId())]);
    }

    public function accept(Request $request): Response
    {
        $schoolId = $this->tenant->schoolId();
        if (!$this->legal->needsAcceptance($schoolId)) {
            return $this->page->redirect($request, 'school.dashboard');
        }
        if (!in_array((string) $request->input('accept_terms', ''), ['1', 'on'], true)) {
            return $this->page->invalid($request, 'legal/accept.twig', ['versions' => $this->legal->versions(), 'pending' => true], ValidationException::single('accept_terms', 'Tick the box to accept the new versions. You can read both first.'));
        }
        $versions = $this->legal->versions();
        $this->legal->record($schoolId, (int) $this->auth->id(), $versions['terms'], $versions['privacy'], gmdate('Y-m-d H:i:s'), $request->ip());
        $this->audit->record('accept_terms', 'school', $schoolId, $versions);
        return $this->page->redirect($request, 'school.dashboard', [], 'Thank you. The new terms and privacy policy apply to your school.');
    }
}
