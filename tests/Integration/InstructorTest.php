<?php

declare(strict_types=1);

namespace Tests\Integration;

/** Instructors: licence, classes taught, deactivation and scope. */
final class InstructorTest extends LessonsTestCase
{
    public function testOwnerAddsAnInstructorWithTheirClasses(): void
    {
        $userId = $this->staff('instructor', $this->school['branch_id'], 'Peter');
        $this->signIn($this->school['owner_id']);
        $form = $this->get($this->base . '/instructors/new');
        $this->assertStatus(200, $form);
        self::assertStringContainsString('Peter', $form->body);

        $none = $this->request('POST', $this->base . '/instructors', ['user_id' => (string) $userId, 'branch_id' => (string) $this->school['branch_id']]);
        $this->assertStatus(422, $none);
        self::assertStringContainsString('Tick at least one class', $none->body);

        $b1 = (string) $this->lookup('licence_classes', 'B1');
        $b2 = (string) $this->lookup('licence_classes', 'B2');
        $this->assertStatus(303, $this->request('POST', $this->base . '/instructors', [
            'user_id' => (string) $userId, 'branch_id' => (string) $this->school['branch_id'],
            'licence_no' => 'di/0042', 'licence_expires_on' => '2099-06-30', 'licence_class_ids' => [$b1, $b2],
        ]));
        $id = (int) $this->db->value('SELECT id FROM instructors WHERE user_id = ?', [$userId]);
        self::assertSame('DI/0042', $this->db->value('SELECT licence_no FROM instructors WHERE id = ?', [$id]));
        self::assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM instructor_licence_classes WHERE instructor_id = ?', [$id]));

        $again = $this->request('POST', $this->base . '/instructors', ['user_id' => (string) $userId, 'branch_id' => (string) $this->school['branch_id'], 'licence_class_ids' => [$b1]]);
        $this->assertStatus(422, $again, 'The same person cannot be added twice.');

        $list = $this->get($this->base . '/instructors');
        self::assertStringContainsString('Peter', $list->body);
        self::assertStringContainsString('B1', $list->body);

        $this->assertStatus(200, $this->get($this->base . '/instructors/' . $id . '/edit'));
        $this->assertStatus(303, $this->request('POST', $this->base . '/instructors/' . $id, [
            'branch_id' => (string) $this->school['branch_id'], 'licence_no' => 'DI/0042', 'licence_class_ids' => [$b2],
        ]));
        self::assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM instructor_licence_classes WHERE instructor_id = ?', [$id]));

        $this->assertStatus(303, $this->request('POST', $this->base . '/instructors/' . $id . '/active', ['active' => '0']));
        self::assertSame(0, (int) $this->db->value('SELECT is_active FROM instructors WHERE id = ?', [$id]));
        $this->assertStatus(303, $this->request('POST', $this->base . '/instructors/' . $id . '/delete'));
        $this->assertStatus(303, $this->request('POST', $this->base . '/instructors/' . $id . '/restore'));
        self::assertNull($this->db->value('SELECT deleted_at FROM instructors WHERE id = ?', [$id]));
    }

    public function testInstructorsCannotManageInstructorsAndOtherSchoolsCannotSeeThem(): void
    {
        $instructor = $this->instructor('Mary');
        $this->signIn($instructor['user_id']);
        $this->assertStatus(403, $this->get($this->base . '/instructors'));
        $this->assertStatus(403, $this->request('POST', $this->base . '/instructors/' . $instructor['instructor_id'] . '/delete'));

        $other = $this->createSchool('Other School');
        $this->signIn($other['owner_id']);
        $this->assertStatus(404, $this->get('/s/' . $other['slug'] . '/app/instructors/' . $instructor['instructor_id'] . '/edit'));
        self::assertStringNotContainsString('Mary', $this->get('/s/' . $other['slug'] . '/app/instructors')->body);
    }
}
