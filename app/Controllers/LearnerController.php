<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\ValidationException;
use App\Repositories\BranchRepository;
use App\Repositories\EnrolmentRepository;
use App\Repositories\LearnerRepository;
use App\Repositories\LessonRepository;
use App\Repositories\LookupRepository;
use App\Repositories\PaymentRepository;
use App\Services\ExportService;
use App\Services\LearnerLinkService;
use App\Services\LearnerService;
use App\Services\LessonService;
use App\Services\ReportService;
use App\Support\PersonName;

final class LearnerController
{
    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly LearnerRepository $learners,
        private readonly BranchRepository $branches,
        private readonly EnrolmentRepository $enrolments,
        private readonly PaymentRepository $payments,
        private readonly LookupRepository $lookups,
        private readonly LearnerService $service,
        private readonly LessonRepository $lessonRows,
        private readonly LessonService $lessons,
        private readonly LearnerLinkService $links,
        private readonly ExportService $exports,
    ) {
    }

    public function index(Request $request): Response
    {
        $scope = $this->auth->branchScope('learners.view');
        $branch = $request->string('branch');
        $deleted = $request->string('status') === 'deleted' && $this->auth->can('learners.restore');
        $list = $this->learners->list(
            $scope,
            $request->string('q'),
            ctype_digit($branch) ? (int) $branch : null,
            $request->string('balance'),
            $deleted,
            $request->int('page', 1),
            $request->string('sort') ?: null,
            $request->string('dir') ?: null,
        );
        return $this->page->render('learners/index.twig', [
            'page' => $list,
            'branchOptions' => $this->branches->options($scope),
            'nav' => 'learners',
        ], ['results' => 'learners/_table.twig']);
    }

    /** Learners matching the list filters, as a CSV file. Needs learners.view and learners.export. */
    public function export(Request $request): Response
    {
        $this->auth->require('learners.view');
        $scope = ReportService::intersect($this->auth->branchScope('learners.view'), $this->auth->branchScope('learners.export'));
        $branch = $request->string('branch');
        return $this->exports->learners(
            $scope,
            $request->string('q'),
            ctype_digit($branch) ? (int) $branch : null,
            $this->auth->can('payments.view') ? $request->string('balance') : '',
            $request->string('status') === 'deleted' && $this->auth->can('learners.restore'),
        );
    }

    /** @return array<string, mixed> */
    private function formData(?array $learner, string $permission): array
    {
        return [
            'learner' => $learner,
            'branchOptions' => $this->branches->options($this->auth->branchScope($permission)),
            'genderOptions' => $this->lookups->options('genders'),
            'idTypeOptions' => $this->lookups->options('id_document_types'),
            'guardianOptions' => $this->lookups->options('guardian_relationships'),
            'kinOptions' => $this->lookups->options('next_of_kin_relationships'),
            'nav' => 'learners',
        ];
    }

    public function create(Request $request): Response
    {
        return $this->page->render('learners/form.twig', $this->formData(null, 'learners.create'));
    }

    public function store(Request $request): Response
    {
        try {
            $result = $this->service->create($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'learners/form.twig', $this->formData(null, 'learners.create'), $e);
        }
        if ($result['duplicates'] !== []) {
            $names = implode(', ', array_map(static fn (array $l): string => PersonName::fromRow($l) . ' (' . $l['learner_no'] . ')', $result['duplicates']));
            $this->session->flash('Check for a duplicate: the phone or ID number matches ' . $names . '.', 'warning');
        }
        $next = $this->auth->can('enrolments.create') ? 'enrolments.create' : 'learners.show';
        $params = $next === 'enrolments.create' ? ['learnerId' => $result['id']] : ['id' => $result['id']];
        return $this->page->redirect($request, $next, $params, 'Learner added. Now choose their course.');
    }

    public function show(Request $request): Response
    {
        $learner = $this->service->find($request->routeInt('id'), 'learners.view', $this->auth->can('learners.restore'));
        $enrolments = $this->enrolments->forLearner((int) $learner['id']);
        $payments = [];
        if ($this->auth->canInBranch('payments.view', (int) $learner['branch_id'])) {
            foreach ($enrolments as $enrolment) {
                $payments[(int) $enrolment['id']] = $this->payments->forEnrolment((int) $enrolment['id']);
            }
        }
        $lessons = [];
        if ($this->auth->canInBranch('lessons.view', (int) $learner['branch_id'])) {
            foreach ($enrolments as $enrolment) {
                $lessons[(int) $enrolment['id']] = $this->lessons->progress($enrolment, (int) $enrolment['course_lessons'])
                    + ['recent' => $this->lessonRows->forEnrolment((int) $enrolment['id'], 5)];
            }
        }
        return $this->page->render('learners/show.twig', ['learner' => $learner, 'enrolments' => $enrolments, 'payments' => $payments, 'lessons' => $lessons,
            'link' => $this->auth->canInBranch('learners.send_link', (int) $learner['branch_id']) ? $this->links->current((int) $learner['id']) : null,
            'nav' => 'learners']);
    }

    /** Sends the learner their own link by SMS; any older link stops working. */
    public function sendLink(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->links->send($id);
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'learners.show', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'learners.show', ['id' => $id], 'Link sent by SMS. It works for ' . LearnerLinkService::LINK_DAYS . ' days.');
    }

    public function edit(Request $request): Response
    {
        return $this->page->render('learners/form.twig', $this->formData($this->service->find($request->routeInt('id'), 'learners.update'), 'learners.update'));
    }

    public function update(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->update($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'learners/form.twig', $this->formData($this->service->find($id, 'learners.update'), 'learners.update'), $e);
        }
        return $this->page->redirect($request, 'learners.show', ['id' => $id], 'Learner saved.');
    }

    public function delete(Request $request): Response
    {
        $this->service->delete($request->routeInt('id'));
        return $this->page->redirect($request, 'learners.index', [], 'Learner deleted.');
    }

    public function restore(Request $request): Response
    {
        $id = $request->routeInt('id');
        $this->service->restore($id);
        return $this->page->redirect($request, 'learners.show', ['id' => $id], 'Learner restored.');
    }

    /** The page that asks the user to confirm erasing a learner's details. */
    public function showErase(Request $request): Response
    {
        $learner = $this->service->find($request->routeInt('id'), 'learners.erase', true);
        return $this->page->render('learners/erase.twig', ['learner' => $learner, 'nav' => 'learners']);
    }

    public function erase(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->erase($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'learners/erase.twig', ['learner' => $this->service->find($id, 'learners.erase', true), 'nav' => 'learners'], $e);
        }
        return $this->page->redirect($request, 'learners.index', [], "The learner's details were erased. Their payments are kept under their learner number.");
    }
}
