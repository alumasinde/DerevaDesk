<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\BranchRepository;
use App\Repositories\LessonRepository;
use App\Repositories\LookupRepository;
use App\Repositories\VehicleRepository;
use App\Support\Plate;
use App\Support\Validator;

/** Training cars: plate, class, insurance and inspection expiry, on or off the road. */
final class VehicleService
{
    public function __construct(
        private readonly VehicleRepository $vehicles,
        private readonly LessonRepository $lessons,
        private readonly BranchRepository $branches,
        private readonly LookupRepository $lookups,
        private readonly Auth $auth,
        private readonly AuditService $audit,
        private readonly ComplianceService $compliance,
    ) {
    }

    /** Finds a car the user may act on with $permission in its branch. @return array<string, mixed> */
    public function find(int $id, string $permission = 'vehicles.view', bool $withDeleted = false): array
    {
        $vehicle = $this->vehicles->find($id, $withDeleted);
        if ($vehicle === null || !$this->auth->canInBranch('vehicles.view', (int) $vehicle['branch_id'])) {
            throw HttpException::notFound();
        }
        $this->auth->requireInBranch($permission, (int) $vehicle['branch_id']);
        return $vehicle;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function clean(array $input, string $permission, ?int $exceptId): array
    {
        $v = new Validator($input);
        $branchIds = array_column($this->branches->options($this->auth->branchScope($permission)), 'value');
        $plateInput = $v->text('plate', 'the number plate', true, 20);
        $plate = $plateInput === null ? null : Plate::normalise($plateInput);
        if ($plateInput !== null && $plate === null) {
            $v->error('plate', 'Enter the plate with letters and digits only, like KDA 123A.');
        }
        $values = [
            'branch_id' => $v->choice('branch_id', 'a branch', $branchIds),
            'plate' => $plate,
            'licence_class_id' => $v->choice('licence_class_id', 'a licence class', array_column($this->lookups->options('licence_classes'), 'value')),
            'make_model' => $v->text('make_model', 'the make and model', false, 100),
            'insurance_expires_on' => $v->date('insurance_expires_on', 'the insurance expiry', false, '2000-01-01', '2100-12-31'),
            'inspection_expires_on' => $v->date('inspection_expires_on', 'the inspection expiry', false, '2000-01-01', '2100-12-31'),
        ];
        if ($plate !== null && !$v->hasError('plate') && $this->vehicles->plateTaken($plate, $exceptId)) {
            $v->error('plate', "{$plate} is already one of your cars.");
        }
        $v->throwIfFailed();
        return $values;
    }

    /** @param array<string, mixed> $input */
    public function create(array $input): int
    {
        $values = $this->clean($input, 'vehicles.create', null);
        $this->auth->requireInBranch('vehicles.create', $values['branch_id']);
        $this->checkPlanLimit();
        $id = $this->vehicles->create($values + ['is_active' => 1]);
        $this->audit->record('create', 'vehicle', $id, ['plate' => $values['plate']]);
        $this->compliance->sync();
        return $id;
    }

    /** @param array<string, mixed> $input */
    public function update(int $id, array $input): void
    {
        $vehicle = $this->find($id, 'vehicles.update');
        $values = $this->clean($input, 'vehicles.update', $id);
        $this->vehicles->update($id, $values);
        $this->audit->record('update', 'vehicle', $id, AuditService::diff($vehicle, $values));
        $this->compliance->sync();
    }

    /** On the road (bookable) or off it. */
    public function setOnRoad(int $id, bool $onRoad): void
    {
        $this->find($id, 'vehicles.set_off_road');
        $this->vehicles->update($id, ['is_active' => $onRoad ? 1 : 0]);
        $this->audit->record('update', 'vehicle', $id, ['is_active' => [$onRoad ? 0 : 1, $onRoad ? 1 : 0]]);
    }

    public function delete(int $id): void
    {
        $this->find($id, 'vehicles.delete');
        $booked = $this->lessons->countBookedFrom('vehicle_id', $id, $this->lookups->idFor('lesson_statuses', 'booked'), gmdate('Y-m-d H:i:s'));
        if ($booked > 0) {
            throw new ValidationException(['_form' => "This car has {$booked} booked " . ($booked === 1 ? 'lesson' : 'lessons') . ' to come. Move or cancel them first.']);
        }
        $this->vehicles->softDelete($id);
        $this->audit->record('delete', 'vehicle', $id);
        $this->compliance->sync();
    }

    /** Stops a new or restored car going past the plan's car limit. Off-road cars count, deleted ones don't. */
    private function checkPlanLimit(): void
    {
        $plan = $this->vehicles->planLimit();
        if ($plan['max_vehicles'] !== null && $this->vehicles->countLive() >= $plan['max_vehicles']) {
            $limit = $plan['max_vehicles'];
            throw new ValidationException(['_form' => "The {$plan['name']} plan allows {$limit} " . ($limit === 1 ? 'car' : 'cars') . '. Delete a car or move to a bigger plan to add another.']);
        }
    }

    /** The NTSA safety-gear items a check ticks off, key = table column. @var array<string, string> */
    public const SAFETY_ITEMS = [
        'dual_controls' => 'Dual controls fitted (instructor brake and clutch)',
        'mirrors' => 'Mirrors in good order',
        'lights' => 'Indicators and hazard lights working',
        'belts_headrests' => 'Seat belts and headrests in place',
        'fire_extinguisher' => 'Fire extinguisher of at least 1 kg, in date',
        'first_aid_kit' => 'First aid kit stocked',
        'signage' => '"CAUTION: DRIVER UNDER INSTRUCTION" signage',
        'branding' => 'School name and contacts marked on the car',
    ];

    /** Records a dated safety-gear check on the car (vehicles.update). @param array<string, mixed> $input */
    public function recordCheck(int $id, array $input): void
    {
        $vehicle = $this->find($id, 'vehicles.update');
        $v = new Validator($input);
        $values = [
            'vehicle_id' => (int) $vehicle['id'],
            'checked_on' => $v->date('checked_on', 'the check date', true, '2000-01-01', '2100-12-31'),
            'notes' => $v->text('notes', 'a note', false, 500),
            'checked_by_user_id' => $this->auth->id(),
        ];
        foreach (array_keys(self::SAFETY_ITEMS) as $item) {
            $values[$item] = in_array((string) ($input[$item] ?? ''), ['1', 'on'], true) ? 1 : 0;
        }
        $v->throwIfFailed();
        $this->vehicles->recordCheck($values);
        $this->audit->record('safety_check', 'vehicle', $id, ['checked_on' => $values['checked_on']] + array_intersect_key($values, self::SAFETY_ITEMS));
    }

    public function restore(int $id): void
    {
        $vehicle = $this->find($id, 'vehicles.restore', true);
        if ($this->vehicles->plateTaken((string) $vehicle['plate'], $id)) {
            throw new ValidationException(['_form' => "Another car already has the plate {$vehicle['plate']}."]);
        }
        $this->checkPlanLimit();
        $this->vehicles->restore($id);
        $this->audit->record('restore', 'vehicle', $id);
        $this->compliance->sync();
    }
}
