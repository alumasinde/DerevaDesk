<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\CourseRepository;
use App\Repositories\LookupRepository;
use App\Services\EnrolmentService;
use App\Services\LearnerService;
use App\Support\LocalTime;

final class EnrolmentController
{
    public function __construct(
        private readonly Page $page,
        private readonly EnrolmentService $service,
        private readonly LearnerService $learners,
        private readonly CourseRepository $courses,
        private readonly LookupRepository $lookups,
        private readonly LocalTime $time,
    ) {
    }

    /** @return array<string, mixed> */
    private function formData(array $learner, ?array $enrolment): array
    {
        return [
            'learner' => $learner,
            'enrolment' => $enrolment,
            'courseOptions' => $this->courses->options(),
            'planOptions' => $this->lookups->options('payment_plan_types'),
            'planCodes' => array_column($this->lookups->all('payment_plan_types'), 'code', 'id'),
            'statusOptions' => $this->lookups->options('enrolment_statuses'),
            'resultOptions' => $this->lookups->options('test_results'),
            'today' => $this->time->today(),
            'nav' => 'learners',
        ];
    }

    public function create(Request $request): Response
    {
        $learner = $this->learners->find($request->routeInt('learnerId'), 'enrolments.create');
        return $this->page->render('enrolments/form.twig', $this->formData($learner, null));
    }

    public function store(Request $request): Response
    {
        $learnerId = $request->routeInt('learnerId');
        try {
            $this->service->create($learnerId, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'enrolments/form.twig', $this->formData($this->learners->find($learnerId, 'enrolments.create'), null), $e);
        }
        return $this->page->redirect($request, 'learners.show', ['id' => $learnerId], 'Enrolled.');
    }

    public function edit(Request $request): Response
    {
        $enrolment = $this->service->find($request->routeInt('id'), 'enrolments.update');
        return $this->page->render('enrolments/form.twig', $this->formData($this->learners->find((int) $enrolment['learner_id']), $enrolment));
    }

    public function update(Request $request): Response
    {
        $id = $request->routeInt('id');
        $enrolment = $this->service->find($id, 'enrolments.update');
        try {
            $this->service->update($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'enrolments/form.twig', $this->formData($this->learners->find((int) $enrolment['learner_id']), $enrolment), $e);
        }
        $warnings = $this->service->updateWarnings();
        return $this->page->redirect($request, 'learners.show', ['id' => (int) $enrolment['learner_id']], $warnings === [] ? 'Enrolment saved.' : 'Enrolment saved. ' . implode(' ', $warnings));
    }

    public function delete(Request $request): Response
    {
        $id = $request->routeInt('id');
        $enrolment = $this->service->find($id, 'enrolments.delete');
        try {
            $this->service->delete($id);
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'learners.show', ['id' => (int) $enrolment['learner_id']], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'learners.show', ['id' => (int) $enrolment['learner_id']], 'Enrolment deleted.');
    }
}
