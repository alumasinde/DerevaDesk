<?php

declare(strict_types=1);

namespace Tests\Integration;

/**
 * The school's public page (docs/16) with fake data: it shows only when published and the
 * school is working, the plan decides apply-and-pay and the trust numbers, and every
 * button on a plan without online applications leads somewhere that works.
 */
final class PublicPageTest extends LessonsTestCase
{
    private string $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->site = '/s/' . $this->school['slug'];
        $id = $this->school['school_id'];
        $this->db->run(
            'INSERT INTO school_public_pages (school_id, is_published, primary_colour, template, show_pass_rate, show_fleet, created_at, updated_at) VALUES (?, 1, ?, ?, 1, 1, NOW(), NOW())',
            [$id, '#0F766E', 'classic'],
        );
        $this->db->run(
            'INSERT INTO courses (school_id, licence_class_id, name, price, deposit, weeks, lessons, show_online, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 4, 20, 1, 1, NOW(), NOW())',
            [$id, $this->lookup('licence_classes', 'B2'), 'Fake test light car course', '18000.00', '5000.00'],
        );
        $this->db->run('UPDATE branches SET show_online = 1 WHERE school_id = ?', [$id]);
        $this->vehicle('TST 701P');
    }

    private function usePlan(string $code): void
    {
        $this->db->run('UPDATE schools SET plan_id = (SELECT id FROM plans WHERE code = ?) WHERE id = ?', [$code, $this->school['school_id']]);
    }

    public function testEveryPageRendersForAPublishedSchool(): void
    {
        $this->usePlan('standard');
        foreach (['', '/about', '/courses', '/apply', '/contact', '/check'] as $path) {
            $page = $this->get($this->site . $path);
            $this->assertStatus(200, $page, $path === '' ? 'home' : $path);
            self::assertStringContainsString('--sc: #0F766E', $page->body, 'the school colour drives the page');
            self::assertStringNotContainsString('not taking online applications', $page->body);
        }
        $home = $this->get($this->site)->body;
        self::assertStringContainsString('Fake test light car course', $home);
        self::assertStringContainsString('href="' . $this->site . '/apply"', $home, 'Apply now leads to the form');
        self::assertStringContainsString('How joining works', $home);
        self::assertStringContainsString('<form method="post" action="' . $this->site . '/apply"', $this->get($this->site . '/apply')->body);
    }

    public function testAnUnpublishedPageOrAPausedSchoolShowsOnlyTheNotice(): void
    {
        $this->db->run('UPDATE school_public_pages SET is_published = 0 WHERE school_id = ?', [$this->school['school_id']]);
        $off = $this->get($this->site);
        $this->assertStatus(200, $off);
        self::assertStringContainsString('not taking online applications', $off->body);
        self::assertStringNotContainsString('Fake test light car course', $off->body);

        $this->db->run('UPDATE school_public_pages SET is_published = 1 WHERE school_id = ?', [$this->school['school_id']]);
        $this->db->run("UPDATE schools SET school_status_id = (SELECT id FROM school_statuses WHERE code = 'suspended') WHERE id = ?", [$this->school['school_id']]);
        foreach (['', '/courses', '/apply'] as $path) {
            self::assertStringContainsString('not taking online applications', $this->get($this->site . $path)->body, 'a suspended school shows no page');
        }
    }

    public function testStarterGetsTheEnquiryPageWithoutApplyOrTrustNumbers(): void
    {
        self::assertSame(
            ['has_apply_pay' => 0, 'has_trust_sections' => 0],
            array_map('intval', $this->db->one("SELECT has_apply_pay, has_trust_sections FROM plans WHERE code = 'starter'") ?? []),
            'Starter leaves out the public-page add-ons, also on a fresh install',
        );
        $this->usePlan('starter');

        $home = $this->get($this->site);
        $this->assertStatus(200, $home);
        self::assertStringNotContainsString('href="' . $this->site . '/apply', $home->body, 'no button leads to a form the plan leaves out');
        self::assertStringNotContainsString('href="' . $this->site . '/check"', $home->body);
        self::assertStringContainsString('Ask about joining', $home->body);
        self::assertStringContainsString('href="' . $this->site . '/contact?course=', $home->body, 'each course asks about itself');
        self::assertStringNotContainsString('>training car<', $home->body, 'the fleet number is a trust section');

        $apply = $this->get($this->site . '/apply');
        self::assertStringContainsString('does not take online applications', $apply->body);
        self::assertStringNotContainsString('name="course_id"', $apply->body);

        $post = $this->request('POST', $this->site . '/apply', [
            'course_id' => '1', 'branch_id' => (string) $this->school['branch_id'], 'first_name' => 'Fake', 'last_name' => 'Applicant',
            'phone' => '0799000111', 'accepted_terms' => 'on',
        ]);
        self::assertNotSame(303, $post->status, 'the plan refuses an application posted by hand');
        self::assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM online_applications WHERE school_id = ?', [$this->school['school_id']]));

        $this->usePlan('standard');
        $home = $this->get($this->site)->body;
        self::assertStringContainsString('href="' . $this->site . '/apply"', $home);
        self::assertStringContainsString('>training car<', $home, 'Standard shows the fleet');
    }

    public function testTheSchoolCanSwitchApplicationsOffOnAPlanThatHasThem(): void
    {
        $this->usePlan('multi_branch');
        $this->db->run('UPDATE school_public_pages SET accepts_applications = 0 WHERE school_id = ?', [$this->school['school_id']]);
        $home = $this->get($this->site)->body;
        self::assertStringNotContainsString('href="' . $this->site . '/apply', $home);
        self::assertStringContainsString('Ask about joining', $home);
    }

    public function testPhotosSitInAFramedCarouselInTheHero(): void
    {
        $this->usePlan('standard');
        foreach (['a', 'b', 'c'] as $i => $name) {
            $this->db->run(
                'INSERT INTO school_public_photos (school_id, file_name, caption, sort_order, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
                [$this->school['school_id'], "fake-{$name}.jpg", "Fake photo {$name}", $i + 1],
            );
        }
        $home = $this->get($this->site)->body;
        self::assertSame(1, substr_count($home, 'data-carousel '), 'one carousel on the home page');
        self::assertSame(3, substr_count($home, 'data-carousel-dot='));
        $hero = substr($home, 0, (int) strpos($home, 'Courses and prices'));
        self::assertStringContainsString('data-carousel', $hero, 'the photos sit in the hero, beside the headline');
        self::assertStringContainsString('rounded-card', substr($hero, (int) strpos($hero, 'data-carousel') - 200, 200), 'framed, not edge to edge');

        $empty = $this->get($this->site . '/courses');
        self::assertStringNotContainsString('data-carousel ', $empty->body);
    }

    public function testNoCoursesShowsAComingSoonCard(): void
    {
        $this->usePlan('standard');
        $this->db->run('UPDATE courses SET show_online = 0 WHERE school_id = ?', [$this->school['school_id']]);
        self::assertStringContainsString('Courses coming soon', $this->get($this->site)->body);
        self::assertStringContainsString('Courses coming soon', $this->get($this->site . '/courses')->body);
    }
}
