<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\BranchRepository;
use App\Repositories\IncidentRepository;
use App\Repositories\InstructorRepository;
use App\Repositories\LearnerRepository;
use App\Repositories\LookupRepository;
use App\Repositories\VehicleRepository;
use App\Support\Validator;

/** Incident log. Fatal accidents must be reported to NTSA at once. */
final class IncidentService
{
    public function __construct(
        private readonly IncidentRepository $incidents,
        private readonly BranchRepository $branches,
        private readonly VehicleRepository $vehicles,
        private readonly InstructorRepository $instructors,
        private readonly LearnerRepository $learners,
        private readonly LookupRepository $lookups,
        private readonly Auth $auth,
        private readonly AuditService $audit,
    ) {
    }

    /** @param array<string, mixed> $input */
    public function record(array $input): int
    {
        $v = new Validator($input);
        $branchIds = array_column($this->branches->options($this->auth->branchScope('incidents.report')), 'value');
        $severityIds = array_column($this->lookups->options('incident_severities'), 'value');
        $values = [
            'branch_id' => $v->choice('branch_id', 'a branch', $branchIds),
            'incident_severity_id' => $v->choice('incident_severity_id', 'how serious it was', $severityIds),
            'occurred_on' => $v->date('occurred_on', 'when it happened', true, '2000-01-01', gmdate('Y-m-d')),
            'description' => $v->text('description', 'what happened', true, 1000),
            'vehicle_id' => $v->integer('vehicle_id', 'the car', 1, PHP_INT_MAX, false),
            'instructor_id' => $v->integer('instructor_id', 'the instructor', 1, PHP_INT_MAX, false),
            'learner_no' => $v->text('learner_no', 'the learner number', false, 20),
            'reported_to_ntsa' => in_array((string) ($input['reported_to_ntsa'] ?? ''), ['1', 'on'], true) ? 1 : 0,
            'created_by_user_id' => $this->auth->id(),
        ];
        if ($values['vehicle_id'] !== null && $this->vehicles->find($values['vehicle_id']) === null) {
            $v->error('vehicle_id', 'That car is not on record.');
        }
        if ($values['instructor_id'] !== null && $this->instructors->find($values['instructor_id']) === null) {
            $v->error('instructor_id', 'That instructor is not on record.');
        }
        $values['learner_id'] = null;
        if ($values['learner_no'] !== null) {
            $learnerId = $this->learners->idByLearnerNo($values['learner_no']);
            if ($learnerId === null) {
                $v->error('learner_no', 'No learner has that number.');
            } else {
                $values['learner_id'] = $learnerId;
            }
        }
        unset($values['learner_no']);
        $v->throwIfFailed();
        if ($values['branch_id'] !== null) {
            $this->auth->requireInBranch('incidents.report', $values['branch_id']);
        }
        $id = $this->incidents->create($values);
        $this->audit->record('incident', 'incident', $id, [
            'severity_id' => $values['incident_severity_id'],
            'occurred_on' => $values['occurred_on'],
            'reported_to_ntsa' => $values['reported_to_ntsa'],
        ]);
        return $id;
    }

    public function markReported(int $id): void
    {
        $incident = $this->find($id);
        if ($incident['reported_to_ntsa']) {
            throw new ValidationException(['_form' => 'This incident is already marked as reported to NTSA.']);
        }
        $this->incidents->markReported($id);
        $this->audit->record('update', 'incident', $id, ['reported_to_ntsa' => [0, 1]]);
    }

    /** @return array<string, mixed> */
    private function find(int $id): array
    {
        $incident = $this->incidents->find($id);
        if ($incident === null || !$this->auth->canInBranch('incidents.view', (int) $incident['branch_id'])) {
            throw HttpException::notFound();
        }
        $this->auth->requireInBranch('incidents.mark_reported', (int) $incident['branch_id']);
        return $incident;
    }
}
