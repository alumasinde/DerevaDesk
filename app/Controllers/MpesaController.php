<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\EnrolmentRepository;
use App\Repositories\LearnerRepository;
use App\Repositories\MpesaCallbackRepository;
use App\Repositories\MpesaStkRepository;
use App\Services\MpesaReviewService;
use App\Services\StkPushService;

/** The M-Pesa review list, manual matching, and STK pushes from an enrolment. */
final class MpesaController
{
    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly MpesaCallbackRepository $callbacks,
        private readonly MpesaStkRepository $stkRequests,
        private readonly LearnerRepository $learners,
        private readonly EnrolmentRepository $enrolments,
        private readonly MpesaReviewService $review,
        private readonly StkPushService $stk,
    ) {
    }

    public function index(Request $request): Response
    {
        $view = $request->string('view', 'review');
        $view = in_array($view, ['review', 'matched', 'dismissed', 'all'], true) ? $view : 'review';
        return $this->page->render('mpesa/index.twig', [
            'page' => $this->callbacks->list(['view' => $view, 'q' => $request->string('q')], $request->int('page', 1)),
            'view' => $view,
            'reviewCount' => $this->callbacks->needsReviewCount(),
            'nav' => 'mpesa',
        ], ['results' => 'mpesa/_table.twig']);
    }

    public function show(Request $request): Response
    {
        return $this->renderShow($request, $this->review->find($request->routeInt('id')));
    }

    public function match(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $paymentId = $this->review->match($id, $request->int('enrolment_id'));
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'mpesa.show', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'payments.show', ['id' => $paymentId], 'Payment matched and recorded.');
    }

    public function dismiss(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->review->dismiss($id, $request->string('reason'));
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'mpesa.show', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'mpesa.index', [], 'Marked as not school fees.');
    }

    public function unmatch(Request $request): Response
    {
        $paymentId = $request->routeInt('id');
        try {
            $callbackId = $this->review->unmatch($paymentId, $request->string('reason'));
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'payments.show', ['id' => $paymentId], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'mpesa.show', ['id' => $callbackId], 'Match undone. The payment is back on the review list.');
    }

    public function stkForm(Request $request): Response
    {
        $enrolment = $this->stk->enrolment($request->routeInt('enrolmentId'));
        return $this->page->render('mpesa/stk.twig', $this->stkData($enrolment));
    }

    public function stkSend(Request $request): Response
    {
        $enrolmentId = $request->routeInt('enrolmentId');
        try {
            $id = $this->stk->push($enrolmentId, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'mpesa/stk.twig', $this->stkData($this->stk->enrolment($enrolmentId)), $e);
        }
        return $this->page->redirect($request, 'mpesa.stk.form', ['enrolmentId' => $enrolmentId, 'sent' => $id], 'Payment request sent. Ask them to enter their M-Pesa PIN.');
    }

    /** Polled by the STK page until M-Pesa answers. */
    public function stkStatus(Request $request): Response
    {
        $stk = $this->stk->find($request->routeInt('id'));
        return $this->page->render('mpesa/_stk_status.twig', ['stk' => $stk]);
    }

    /** @param array<string, mixed> $enrolment @return array<string, mixed> */
    private function stkData(array $enrolment): array
    {
        return [
            'enrolment' => $enrolment,
            'configured' => $this->stk->isConfigured(),
            'recent' => $this->stkRequests->recentForEnrolment((int) $enrolment['id']),
            'nav' => 'payments',
        ];
    }

    /** @param array<string, mixed> $callback */
    private function renderShow(Request $request, array $callback): Response
    {
        $search = strtoupper(trim($request->string('learner')));
        $learner = null;
        $enrolments = [];
        if ($search !== '') {
            $learnerId = $this->learners->idByLearnerNo($search);
            $learner = $learnerId === null ? null : $this->learners->find($learnerId);
            if ($learner !== null && $this->auth->canInBranch('learners.view', (int) $learner['branch_id'])) {
                $enrolments = $this->enrolments->forLearner((int) $learner['id']);
            } else {
                $learner = null;
            }
        }
        return $this->page->render('mpesa/show.twig', [
            'callback' => $callback,
            'payload' => json_encode(json_decode((string) $callback['payload'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'search' => $search,
            'learner' => $learner,
            'enrolments' => $enrolments,
            'nav' => 'mpesa',
        ]);
    }
}
