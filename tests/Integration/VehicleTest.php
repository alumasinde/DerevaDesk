<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\BranchService;
use App\Support\Plate;

/** Cars: plates, expiries, off the road, branch scope and tenant isolation. */
final class VehicleTest extends LessonsTestCase
{
    public function testPlatesAreShownUpperCaseWithOneSpace(): void
    {
        self::assertSame('KDA 123A', Plate::normalise('kda123a'));
        self::assertSame('KMFA 123B', Plate::normalise(' kmfa 123 b '));
        self::assertSame('KDA 123A', Plate::normalise('KDA-123A'));
        self::assertNull(Plate::normalise('KDA 123A!'));
        self::assertNull(Plate::normalise(''));
    }

    public function testOwnerAddsEditsAndDeletesACar(): void
    {
        $this->signIn($this->school['owner_id']);
        $class = (string) $this->lookup('licence_classes', 'B2');
        $this->assertStatus(200, $this->get($this->base . '/cars/new'));
        $this->assertStatus(303, $this->request('POST', $this->base . '/cars', [
            'plate' => 'tst 123a', 'branch_id' => (string) $this->school['branch_id'], 'licence_class_id' => $class,
            'make_model' => 'Sample hatchback', 'insurance_expires_on' => '2099-01-31',
        ]));
        $id = (int) $this->db->value('SELECT id FROM vehicles WHERE school_id = ? AND plate = ?', [$this->school['school_id'], 'TST 123A']);
        self::assertGreaterThan(0, $id);

        $dupe = $this->request('POST', $this->base . '/cars', ['plate' => 'TST123A', 'branch_id' => (string) $this->school['branch_id'], 'licence_class_id' => $class]);
        $this->assertStatus(422, $dupe);
        self::assertStringContainsString('already one of your cars', $dupe->body);

        $list = $this->get($this->base . '/cars');
        $this->assertStatus(200, $list);
        self::assertStringContainsString('TST 123A', $list->body);

        $this->assertStatus(303, $this->request('POST', $this->base . '/cars/' . $id . '/road', ['on_road' => '0']));
        self::assertSame(0, (int) $this->db->value('SELECT is_active FROM vehicles WHERE id = ?', [$id]));
        self::assertStringContainsString('Off the road', $this->get($this->base . '/cars?status=off_road')->body);

        $this->assertStatus(303, $this->request('POST', $this->base . '/cars/' . $id, [
            'plate' => 'TST 123A', 'branch_id' => (string) $this->school['branch_id'], 'licence_class_id' => $class, 'inspection_expires_on' => '2000-01-01',
        ]));
        self::assertStringContainsString('Expired', $this->get($this->base . '/cars')->body);

        $this->assertStatus(303, $this->request('POST', $this->base . '/cars/' . $id . '/delete'));
        self::assertStringNotContainsString('TST 123A', $this->get($this->base . '/cars')->body);
        $this->assertStatus(303, $this->request('POST', $this->base . '/cars/' . $id . '/restore'));
        self::assertStringContainsString('TST 123A', $this->get($this->base . '/cars')->body);
    }

    public function testBranchStaffOnlyManageTheirBranchCars(): void
    {
        $other = $this->actingAs($this->school['owner_id'])->get(BranchService::class)->create(['name' => 'Second branch']);
        $mine = $this->vehicle('TST 001A');
        $theirs = $this->vehicle('TST 002A', 'B2', $other);
        $manager = $this->staff('branch_manager', $this->school['branch_id']);
        $clerk = $this->staff('accounts_clerk', $this->school['branch_id']);

        $this->signIn($manager);
        $list = $this->get($this->base . '/cars');
        self::assertStringContainsString('TST 001A', $list->body);
        self::assertStringNotContainsString('TST 002A', $list->body);
        $this->assertStatus(200, $this->get($this->base . '/cars/' . $mine . '/edit'));
        $this->assertStatus(404, $this->get($this->base . '/cars/' . $theirs . '/edit'));
        $this->assertStatus(422, $this->request('POST', $this->base . '/cars', [
            'plate' => 'TST 003A', 'branch_id' => (string) $other, 'licence_class_id' => (string) $this->lookup('licence_classes', 'B2'),
        ]), 'A manager cannot add a car to another branch.');

        $this->signIn($clerk);
        $this->assertStatus(403, $this->get($this->base . '/cars'));
        $this->assertStatus(403, $this->request('POST', $this->base . '/cars/' . $mine . '/delete'));
    }

    public function testAnotherSchoolCannotSeeTheCar(): void
    {
        $id = $this->vehicle('TST 009A');
        $other = $this->createSchool('Other School');
        $this->signIn($other['owner_id']);
        $this->assertStatus(404, $this->get('/s/' . $other['slug'] . '/app/cars/' . $id . '/edit'));
        $this->assertStatus(404, $this->request('POST', '/s/' . $other['slug'] . '/app/cars/' . $id . '/delete'));
        self::assertStringNotContainsString('TST 009A', $this->get('/s/' . $other['slug'] . '/app/cars')->body);
    }
}
