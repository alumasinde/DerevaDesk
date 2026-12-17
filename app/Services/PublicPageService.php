<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Session;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Repositories\ApplicationRepository;
use App\Repositories\CounterRepository;
use App\Repositories\EnquiryRepository;
use App\Repositories\LookupRepository;
use App\Repositories\PublicPageRepository;
use App\Support\Money;
use App\Support\Phone;
use App\Support\Validator;

/**
 * The school's public page (docs/16): the page data, the enquiry and apply
 * forms, "check my application" by phone and SMS code, and the page settings
 * the owner saves. Tenant-scoped; the public routes resolve the school by slug.
 */
final class PublicPageService
{
    public const MIN_RESULTS_FOR_RATE = 20;

    /** The page templates a school can pick. Key => label for the settings form. */
    public const TEMPLATES = ['classic' => 'Classic', 'bold' => 'Bold'];

    /** Curated brand colours for the settings swatch picker (all pass the white-text contrast check). */
    public const PALETTE = [
        'Safari blue' => '#1D4ED8',
        'Teal' => '#0F766E',
        'Forest' => '#15803D',
        'Sunset' => '#C2410C',
        'Maroon' => '#9F1239',
        'Plum' => '#7E22CE',
        'Coffee' => '#713F12',
        'Charcoal' => '#1F2937',
    ];

    public const MAX_PHOTOS = 8;
    private const MAX_UPLOAD_BYTES = 8 * 1024 * 1024;
    private const PHOTO_MAX_PX = 1600;

    /** The copy a page falls back to when the school leaves a text field empty. */
    private const DEFAULT_ABOUT = 'We train careful, confident drivers: classroom theory first, then yard practice, then supervised road lessons in a dual-control car. You finish with a mock test before we book your NTSA test.';
    private const DEFAULT_REQUIREMENTS = "National ID or birth certificate\nTwo passport photos\nPDL for continuing learners";

    private const CODE_MINUTES = 10;
    private const CODE_TRIES = 5;
    private const CODE_GAP_SECONDS = 60;
    private const SESSION_MINUTES = 30;

    public function __construct(
        private readonly Database $db,
        private readonly PublicPageRepository $pages,
        private readonly ApplicationRepository $applications,
        private readonly EnquiryRepository $enquiries,
        private readonly CounterRepository $counters,
        private readonly LookupRepository $lookups,
        private readonly StkPushService $stk,
        private readonly SmsService $sms,
        private readonly AuditService $audit,
        private readonly Session $session,
        private readonly TenantContext $tenant,
        private readonly Config $config,
    ) {
    }

    /**
     * Everything the public page renders. When the page is off or the school is
     * not working, 'published' is false and the rest is empty.
     *
     * @return array<string, mixed>
     */
    public function page(): array
    {
        $school = $this->tenant->school();
        $settings = $this->pages->settingsOrDefaults();
        $published = $this->published($school, $settings);
        $rate = ['results' => 0, 'rate' => 0];
        if ($published && PlanFeatures::has($school, 'has_trust_sections') && (int) $settings['show_pass_rate'] === 1) {
            $rate = $this->pages->passRate();
        }
        // canApply: the online application form itself (plan feature, and the
        // school can switch it off in page settings). canDeposit: paying that
        // deposit by M-Pesa STK (needs Daraja too).
        $canApply = $published && PlanFeatures::has($school, 'has_apply_pay') && (int) ($settings['accepts_applications'] ?? 1) === 1;
        $courses = $published ? $this->pages->onlineCourses() : [];
        return [
            'published' => $published,
            'settings' => $settings,
            'logoUrl' => ($settings['logo_path'] ?? null) !== null ? '/s/' . rawurlencode($this->tenant->slug()) . '/media/logo' : null,
            'template' => array_key_exists($settings['template'] ?? '', self::TEMPLATES) ? $settings['template'] : 'classic',
            'headline' => (string) $settings['tagline'] !== '' ? $settings['tagline'] : $this->defaultTagline(),
            'aboutText' => (string) $settings['about_text'] !== '' ? $settings['about_text'] : self::DEFAULT_ABOUT,
            'requirementsText' => (string) $settings['requirements_text'] !== '' ? $settings['requirements_text'] : self::DEFAULT_REQUIREMENTS,
            'courses' => $courses,
            'learnerCount' => $published ? $this->pages->learnerCount() : 0,
            'branches' => $published ? $this->pages->onlineBranches() : [],
            'photos' => $published ? $this->photos() : [],
            'canApply' => $canApply,
            'canDeposit' => $canApply && $this->stk->isConfigured(),
            'showRate' => $rate['results'] >= self::MIN_RESULTS_FOR_RATE,
            'passRate' => $rate,
            'fleetCount' => $published && PlanFeatures::has($school, 'has_trust_sections') && (int) $settings['show_fleet'] === 1 ? $this->pages->fleetCount() : null,
            'courseOptions' => $this->pages->onlineCourseOptions(),
            'branchOptions' => $this->pages->onlineBranchOptions(),
            'documentOptions' => $this->lookups->options('id_document_types'),
            'guardianOptions' => $this->lookups->options('guardian_relationships'),
            'expiryDays' => $this->expiryDays(),
        ];
    }

    public function expiryDays(): int
    {
        return max(1, $this->config->int('PUBLIC_APPLICATION_EXPIRY_DAYS', 3));
    }

    /** The headline a page shows when the school writes no tagline. */
    public function defaultTagline(): string
    {
        return 'Learn to drive with ' . $this->tenant->school()['name'];
    }

    /** @return array{about: string, requirements: string} */
    public function defaultCopy(): array
    {
        return ['about' => self::DEFAULT_ABOUT, 'requirements' => self::DEFAULT_REQUIREMENTS];
    }

    // ---------------------------------------------------------------- page settings

    /** The form's starting values plus context for the preview link. @return array<string, mixed> */
    public function pageSettingsData(): array
    {
        $school = $this->tenant->school();
        $settings = $this->pages->settingsOrDefaults();
        return [
            'settings' => $settings,
            'logoUrl' => ($settings['logo_path'] ?? null) !== null ? '/s/' . rawurlencode($this->tenant->slug()) . '/media/logo' : null,
            'pageUrl' => $this->tenant->slug(),
            'canApplyOnline' => PlanFeatures::has($school, 'has_apply_pay'),
            'hasApplyPay' => PlanFeatures::has($school, 'has_apply_pay'),
            'hasTrust' => PlanFeatures::has($school, 'has_trust_sections'),
            'daraja' => $this->stk->isConfigured(),
            'passRate' => $this->pages->passRate(),
            'fleetCount' => $this->pages->fleetCount(),
            'courseCount' => count($this->pages->onlineCourses()),
            'branchCount' => count($this->pages->onlineBranches()),
            'templateOptions' => array_map(
                static fn (string $key, string $label): array => ['value' => $key, 'label' => $label],
                array_keys(self::TEMPLATES),
                array_values(self::TEMPLATES),
            ),
            'defaultTagline' => $this->defaultTagline(),
            'defaultAbout' => self::DEFAULT_ABOUT,
            'defaultRequirements' => self::DEFAULT_REQUIREMENTS,
            'photos' => $this->photos(),
            'maxPhotos' => self::MAX_PHOTOS,
            'palette' => array_map(
                static fn (string $label, string $colour): array => ['label' => $label, 'colour' => $colour],
                array_keys(self::PALETTE),
                array_values(self::PALETTE),
            ),
        ];
    }

    /**
     * Saves the page settings. The colour must reach 4.5:1 contrast against
     * white in both directions, else the save refuses (docs/16).
     *
     * @param array<string, mixed> $input
     */
    public function saveSettings(array $input): void
    {
        $v = new Validator($input);
        $colour = strtoupper(trim((string) ($input['primary_colour'] ?? '')));
        if (!preg_match('/^#[0-9A-F]{6}$/', $colour)) {
            $v->error('primary_colour', 'Give a colour like #1D4ED8.');
        } elseif (!self::contrastOk($colour)) {
            $v->error('primary_colour', 'That colour is too light for white text. Pick a deeper shade.');
        }
        $requirements = $v->text('requirements_text', 'the documents list', false, 2000);
        $tagline = $v->text('tagline', 'the tagline', false, 160);
        $about = $v->text('about_text', 'the about text', false, 4000);
        $template = (string) ($input['template'] ?? '');
        if (!array_key_exists($template, self::TEMPLATES)) {
            $v->error('template', 'Choose a page template from the list.');
            $template = 'classic';
        }
        $whatsapp = $v->phone('whatsapp_phone', false);
        $v->throwIfFailed();
        $values = [
            'is_published' => $v->boolean('is_published') ? 1 : 0,
            'primary_colour' => $colour,
            'tagline' => $tagline,
            'requirements_text' => $requirements,
            'about_text' => $about,
            'template' => $template,
            'whatsapp_phone' => $whatsapp,
            'accepts_applications' => $v->boolean('accepts_applications') ? 1 : 0,
            'show_pass_rate' => $v->boolean('show_pass_rate') ? 1 : 0,
            'show_fleet' => $v->boolean('show_fleet') ? 1 : 0,
            'show_about' => $v->boolean('show_about') ? 1 : 0,
            'show_stats' => $v->boolean('show_stats') ? 1 : 0,
            'show_branches' => $v->boolean('show_branches') ? 1 : 0,
            'show_requirements' => $v->boolean('show_requirements') ? 1 : 0,
        ];
        $this->pages->saveSettings($values);
        $this->audit->record('update', 'school_public_page', (int) $this->tenant->schoolId(), $values);
    }

    /** WCAG contrast: the colour must reach 4.5:1 against white (text on it, or it as text on white). */
    private static function contrastOk(string $hex): bool
    {
        [$r, $g, $b] = [hexdec(substr($hex, 1, 2)) / 255, hexdec(substr($hex, 3, 2)) / 255, hexdec(substr($hex, 5, 2)) / 255];
        $lin = static fn (float $c): float => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        $l = 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);
        return (1.05 / ($l + 0.05)) >= 4.5;
    }

    // ---------------------------------------------------------------- photos

    /** The gallery photos with their public URLs. @return list<array<string, mixed>> */
    private function photos(): array
    {
        $base = '/s/' . rawurlencode($this->tenant->slug()) . '/media/';
        return array_map(
            static fn (array $p): array => $p + ['url' => $base . rawurlencode((string) $p['file_name'])],
            $this->pages->photos(),
        );
    }

    /**
     * Stores uploaded gallery photos: validates, fixes rotation, resizes to
     * 1600px and re-encodes as JPEG under storage/uploads/public/{school}/ so
     * nothing the school uploads ever lands in the webroot.
     *
     * @param list<array<string, mixed>> $files normalised $_FILES entries
     * @return int how many photos were saved
     */
    public function uploadPhotos(array $files): int
    {
        if ($files === []) {
            throw ValidationException::single('photos', 'Choose one or more photos first.');
        }
        $dir = $this->photoDir();
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            throw ValidationException::single('photos', 'The photo folder could not be created.');
        }
        $room = self::MAX_PHOTOS - count($this->pages->photos());
        $sort = $this->pages->nextPhotoSort();
        $saved = 0;
        $errors = [];
        foreach ($files as $file) {
            $name = (string) ($file['name'] ?? 'A photo');
            if ($saved >= $room) {
                $errors[] = 'The gallery holds ' . self::MAX_PHOTOS . ' photos; remove some first.';
                break;
            }
            if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
                $errors[] = $name . ' did not upload. Try a smaller file.';
                continue;
            }
            if ((int) ($file['size'] ?? 0) > self::MAX_UPLOAD_BYTES) {
                $errors[] = $name . ' is over 8 MB.';
                continue;
            }
            $image = self::decodeImage((string) $file['tmp_name']);
            if ($image === null) {
                $errors[] = $name . ' is not a JPG, PNG or WebP photo.';
                continue;
            }
            // No extension: the router's slug params allow no dots, so media
            // URLs stay /s/{school}/media/{file} and the .jpg lives only on disk.
            $fileName = gmdate('YmdHis') . '-' . bin2hex(random_bytes(4));
            imagejpeg($image, $dir . '/' . $fileName . '.jpg', 82);
            imagedestroy($image);
            $this->pages->addPhoto($fileName, '', $sort++);
            $saved++;
        }
        if ($saved === 0) {
            throw ValidationException::single('photos', $errors === [] ? 'No photo could be saved.' : implode(' ', $errors));
        }
        $this->audit->record('update', 'school_public_page', (int) $this->tenant->schoolId(), ['photos_added' => $saved]);
        return $saved;
    }

    /**
     * Stores the school logo: decoded like a photo, shrunk to 512px and saved
     * as PNG (logos keep their transparency) at storage/uploads/public/{id}/logo.png.
     *
     * @param array<string, mixed> $file a normalised $_FILES entry
     */
    public function uploadLogo(array $file): void
    {
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            throw ValidationException::single('logo', 'Choose a logo image first.');
        }
        if ((int) ($file['size'] ?? 0) > self::MAX_UPLOAD_BYTES) {
            throw ValidationException::single('logo', 'That file is over 8 MB.');
        }
        $image = self::decodeImage((string) $file['tmp_name']);
        if ($image === null) {
            throw ValidationException::single('logo', 'Use a JPG, PNG or WebP image.');
        }
        $dir = $this->photoDir();
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            throw ValidationException::single('logo', 'The photo folder could not be created.');
        }
        // PNG keeps transparency; 512px covers nav, footer and print sizes.
        $w = imagesx($image);
        $h = imagesy($image);
        $scale = max($w, $h) > 512 ? 512 / max($w, $h) : 1.0;
        $dst = imagecreatetruecolor(max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagecopyresampled($dst, $image, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);
        imagedestroy($image);
        imagepng($dst, $dir . '/logo.png', 6);
        imagedestroy($dst);
        $this->pages->saveSettings(['logo_path' => 'logo.png']);
        $this->audit->record('update', 'school_public_page', (int) $this->tenant->schoolId(), ['logo' => 'replaced']);
    }

    public function deletePhoto(int $id): void
    {
        $photo = $this->pages->photo($id);
        if ($photo === null) {
            throw HttpException::notFound();
        }
        $this->pages->deletePhoto($id);
        $path = $this->photoDir() . '/' . basename((string) $photo['file_name']) . '.jpg';
        if (is_file($path)) {
            unlink($path);
        }
        $this->audit->record('update', 'school_public_page', (int) $this->tenant->schoolId(), ['photo_removed' => $id]);
    }

    /**
     * The stored file behind a media URL. The logo serves whenever the school
     * resolves (admins preview it before publishing); photos only while the
     * page is published.
     *
     * @return array{path: string, mime: string}|null
     */
    public function photoFile(string $fileName): ?array
    {
        $fileName = basename($fileName);
        if ($fileName === 'logo') {
            $path = $this->photoDir() . '/logo.png';
            return is_file($path) ? ['path' => $path, 'mime' => 'image/png'] : null;
        }
        if (!preg_match('/^[a-z0-9-]{8,64}$/', $fileName)) {
            return null;
        }
        $school = $this->tenant->school();
        $settings = $this->pages->settingsOrDefaults();
        if (!$this->published($school, $settings)) {
            return null;
        }
        $path = $this->photoDir() . '/' . $fileName . '.jpg';
        return is_file($path) ? ['path' => $path, 'mime' => 'image/jpeg'] : null;
    }

    private function photoDir(): string
    {
        return $this->config->basePath() . '/storage/uploads/public/' . $this->tenant->schoolId();
    }

    /** Decodes the upload, honours EXIF rotation and shrinks it to the display size. */
    private static function decodeImage(string $path): ?\GdImage
    {
        $info = @getimagesize($path);
        if ($info === false) {
            return null;
        }
        $img = match ($info['mime'] ?? '') {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => @imagecreatefromwebp($path),
            default => false,
        };
        if ($img === false) {
            return null;
        }
        if (($info['mime'] ?? '') === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($path);
            $img = match ((int) (is_array($exif) ? ($exif['Orientation'] ?? 1) : 1)) {
                3 => imagerotate($img, 180, 0),
                6 => imagerotate($img, -90, 0),
                8 => imagerotate($img, 90, 0),
                default => $img,
            };
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $scale = max($w, $h) > self::PHOTO_MAX_PX ? self::PHOTO_MAX_PX / max($w, $h) : 1.0;
        $dst = imagecreatetruecolor(max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
        imagecopyresampled($dst, $img, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);
        imagedestroy($img);
        return $dst;
    }

    // ---------------------------------------------------------------- enquiry

    /** @param array<string, mixed> $input */
    public function enquire(array $input): void
    {
        $this->requirePublished();
        $this->honeypot($input);
        $v = new Validator($input);
        $branchIds = array_column($this->pages->onlineBranchOptions(), 'value');
        $courseIds = array_column($this->pages->onlineCourseOptions(), 'value');
        $values = [
            'branch_id' => $v->choice('branch_id', 'a branch', $branchIds),
            'course_id' => $v->choice('course_id', 'a course', $courseIds, false),
            'first_name' => $v->name('first_name', 'a first name'),
            'last_name' => $v->name('last_name', 'a last name'),
            'phone' => Phone::normalise((string) $v->phone('phone')),
            'message' => $v->text('message', 'a message', false, 1000),
        ];
        $v->throwIfFailed();
        $id = $this->enquiries->create($values + ['online_enquiry_status_id' => $this->lookups->idFor('online_enquiry_statuses', 'new')]);
        $this->audit->record('create', 'online_enquiry', $id, ['branch_id' => $values['branch_id']]);
    }

    // ---------------------------------------------------------------- apply

    /**
     * Creates the application (awaiting_deposit) and sends the deposit prompt
     * when the school can take online payments.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed> the application
     */
    public function apply(array $input): array
    {
        $this->requirePublished();
        $this->honeypot($input);
        $school = $this->tenant->school();
        $settings = $this->pages->settingsOrDefaults();
        if (!PlanFeatures::has($school, 'has_apply_pay') || (int) ($settings['accepts_applications'] ?? 1) !== 1) {
            throw HttpException::notFound();
        }
        $v = new Validator($input);
        $branchIds = array_column($this->pages->onlineBranchOptions(), 'value');
        $courses = [];
        foreach ($this->pages->onlineCourses() as $c) {
            $courses[(int) $c['id']] = $c;
        }
        $values = [
            'branch_id' => $v->choice('branch_id', 'a branch', $branchIds),
            'course_id' => $v->choice('course_id', 'a course', array_keys($courses)),
            'first_name' => $v->name('first_name', 'a first name'),
            'middle_name' => $v->name('middle_name', 'a middle name', false),
            'last_name' => $v->name('last_name', 'a last name'),
            'phone' => Phone::normalise((string) $v->phone('phone')),
            'id_document_type_id' => $v->choice('id_document_type_id', 'an ID type', array_column($this->lookups->options('id_document_types'), 'value'), false),
            'id_number' => $v->text('id_number', 'an ID number', false, 30),
            'date_of_birth' => $v->date('date_of_birth', 'the date of birth', false, '1920-01-01', gmdate('Y-m-d')),
        ];
        if ($values['id_number'] !== null) {
            $values['id_number'] = strtoupper((string) $values['id_number']);
            if ($values['id_document_type_id'] === null) {
                $v->error('id_document_type_id', 'Choose the ID type for this number.');
            }
        }
        $minor = LearnerService::isMinor($values['date_of_birth'], gmdate('Y-m-d'));
        $values += [
            'guardian_first_name' => $v->name('guardian_first_name', "the parent's or guardian's first name", $minor),
            'guardian_middle_name' => $v->name('guardian_middle_name', "the parent's or guardian's middle name", false),
            'guardian_last_name' => $v->name('guardian_last_name', "the parent's or guardian's last name", $minor),
            'guardian_phone' => Phone::normalise((string) ($v->phone('guardian_phone', $minor) ?? '')),
            'guardian_relationship_id' => $v->choice('guardian_relationship_id', 'who they are to you', array_column($this->lookups->options('guardian_relationships'), 'value'), $minor),
        ];
        if (!$minor && $values['date_of_birth'] !== null) {
            foreach (['guardian_first_name', 'guardian_middle_name', 'guardian_last_name', 'guardian_phone', 'guardian_relationship_id'] as $key) {
                $values[$key] = null;
            }
        }
        if (!$v->boolean('accepted_terms')) {
            $v->error('accepted_terms', "Tick the box to accept the school's terms and privacy notice.");
        }
        $course = $values['course_id'] === null ? null : $courses[(int) $values['course_id']];
        $deposit = $course === null || $course['deposit'] === null ? null : (float) $course['deposit'];
        $canPay = PlanFeatures::has($school, 'has_apply_pay') && $this->stk->isConfigured();
        $v->throwIfFailed();

        $application = $this->db->transaction(function () use ($values, $deposit): array {
            $number = 'APP' . str_pad((string) $this->counters->next('application_no'), 6, '0', STR_PAD_LEFT);
            $id = $this->applications->create($values + [
                'application_number' => $number,
                'online_application_status_id' => $this->lookups->idFor('online_application_statuses', 'awaiting_deposit'),
                'deposit_amount' => $deposit === null ? null : Money::toDecimal((int) round($deposit * 100)),
                'expires_at' => gmdate('Y-m-d H:i:s', time() + $this->expiryDays() * 86400),
            ]);
            $this->audit->record('create', 'online_application', $id, ['application_number' => $number, 'branch_id' => $values['branch_id'], 'course_id' => $values['course_id']]);
            return $this->applications->find($id);
        });

        $pushed = false;
        if ($deposit !== null && $deposit > 0 && $canPay) {
            try {
                $stkId = $this->stk->pushForApplication($application);
                $this->applications->update((int) $application['id'], ['mpesa_stk_request_id' => $stkId]);
                $application['mpesa_stk_request_id'] = $stkId;
                $pushed = true;
            } catch (ValidationException $e) {
                $application['stk_error'] = $e->errors['_form'] ?? 'The M-Pesa prompt could not be sent.';
            }
        }
        $this->sms->queue('other', (string) $application['phone'], sprintf(
            '%s: Hi %s, we got your application %s for %s.%s Keep this number to check your status.',
            $this->sms->schoolName(),
            (string) $application['first_name'],
            (string) $application['application_number'],
            (string) $application['course_name'],
            $pushed
                ? ' Enter your M-Pesa PIN to pay the deposit of KES ' . number_format((float) $deposit) . '.'
                : ($deposit !== null && $deposit > 0 ? ' The school will call you to arrange the deposit of KES ' . number_format((float) $deposit) . '.' : ' The school will call you about joining.'),
        ), 'online_application', (int) $application['id'], null, (int) $application['branch_id']);
        return $application;
    }

    // ---------------------------------------------------------------- check my application

    /** The latest live application for a phone, or null. @return array<string, mixed>|null */
    private function byPhone(string $phone): ?array
    {
        return $this->db->one(
            'SELECT a.* FROM online_applications a JOIN online_application_statuses s ON s.id = a.online_application_status_id
              WHERE a.school_id = ? AND a.phone = ? AND a.deleted_at IS NULL AND s.code IN (\'awaiting_deposit\', \'paid\')
              ORDER BY a.created_at DESC LIMIT 1',
            [$this->tenant->schoolId(), $phone],
        );
    }

    /** Sends a one-time code to the applicant's phone (same limits as the learner link). */
    public function sendCheckCode(array $input): void
    {
        $v = new Validator($input);
        $phone = Phone::normalise((string) $v->phone('phone'));
        $number = $v->text('application_number', 'your application number', false, 20);
        $v->throwIfFailed();
        $application = $number !== null && $number !== ''
            ? $this->applications->findByNumber((string) $number)
            : $this->byPhone((string) $phone);
        if ($application === null || (string) $application['phone'] !== (string) $phone) {
            throw ValidationException::single('phone', 'We could not find an application for that phone. Check the number and application number.');
        }
        if ($application['check_code_expires_at'] !== null && strtotime($application['check_code_expires_at'] . ' UTC') - self::CODE_MINUTES * 60 + self::CODE_GAP_SECONDS > time()) {
            throw ValidationException::single('code', 'A code was sent less than a minute ago. Wait for the SMS.');
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->applications->update((int) $application['id'], [
            'check_code_hash' => password_hash($code, PASSWORD_DEFAULT),
            'check_code_expires_at' => gmdate('Y-m-d H:i:s', time() + self::CODE_MINUTES * 60),
            'check_code_attempts' => 0,
        ]);
        $message = sprintf('%s: Your code is %s. It works for %d minutes. Do not share it.', $this->sms->schoolName(), $code, self::CODE_MINUTES);
        $smsId = $this->sms->queue('one_time_code', (string) $application['phone'], $message, 'online_application', (int) $application['id'], null, (int) $application['branch_id'], str_replace($code, '******', $message));
        if ($smsId === null) {
            throw ValidationException::single('phone', 'That phone number cannot take SMS.');
        }
        $this->sms->deliver($smsId);
    }

    /** Checks the code; the right one opens the status view for 30 minutes. */
    public function verifyCheckCode(array $input): void
    {
        $v = new Validator($input);
        $phone = Phone::normalise((string) $v->phone('phone'));
        $v->throwIfFailed();
        $application = $this->byPhone((string) $phone) ?? throw ValidationException::single('phone', 'We could not find an application for that phone.');
        $code = preg_replace('/\D+/', '', (string) ($input['code'] ?? '')) ?? '';
        if ($application['check_code_hash'] === null || $application['check_code_expires_at'] === null || strtotime($application['check_code_expires_at'] . ' UTC') <= time()) {
            throw ValidationException::single('code', 'That code has expired. Ask for a new one.');
        }
        $tries = (int) $application['check_code_attempts'];
        if ($tries >= self::CODE_TRIES) {
            throw ValidationException::single('code', 'Too many wrong tries. Ask for a new code.');
        }
        if ($code === '' || !password_verify($code, (string) $application['check_code_hash'])) {
            $this->applications->update((int) $application['id'], ['check_code_attempts' => $tries + 1]);
            $left = self::CODE_TRIES - $tries - 1;
            throw ValidationException::single('code', $left > 0 ? "That code is not right. {$left} " . ($left === 1 ? 'try' : 'tries') . ' left.' : 'Too many wrong tries. Ask for a new code.');
        }
        $this->applications->update((int) $application['id'], ['check_code_hash' => null, 'check_code_expires_at' => null, 'check_code_attempts' => 0]);
        $this->session->regenerate();
        $this->session->set($this->checkSessionKey(), ['phone' => $application['phone'], 'until' => time() + self::SESSION_MINUTES * 60]);
    }

    private function checkSessionKey(): string
    {
        return 'application_check.' . $this->tenant->schoolId();
    }

    /** The applications the checked phone can see, or null when not verified. @return list<array<string, mixed>>|null */
    public function checkedApplications(): ?array
    {
        $check = $this->session->get($this->checkSessionKey());
        if (!is_array($check) || (int) ($check['until'] ?? 0) <= time()) {
            return null;
        }
        return $this->db->all(
            'SELECT a.application_number, a.first_name, a.last_name, a.paid_at, a.created_at, a.reject_reason,
                    c.name AS course_name, lc.code AS class_code, b.name AS branch_name, s.code AS status_code, s.name AS status_name
               FROM online_applications a
               JOIN online_application_statuses s ON s.id = a.online_application_status_id
               JOIN courses c ON c.id = a.course_id JOIN licence_classes lc ON lc.id = c.licence_class_id
               JOIN branches b ON b.id = a.branch_id
              WHERE a.school_id = ? AND a.phone = ? AND a.deleted_at IS NULL ORDER BY a.created_at DESC',
            [$this->tenant->schoolId(), $check['phone']],
        );
    }

    // ---------------------------------------------------------------- admin decisions

    /** Marks the application paid (the matcher calls this when the deposit lands). */
    public function markPaid(int $applicationId, string $amount, string $receipt): void
    {
        $this->applications->updateAcrossSchools($applicationId, [
            'online_application_status_id' => $this->lookups->idFor('online_application_statuses', 'paid'),
            'paid_at' => gmdate('Y-m-d H:i:s'),
            'paid_amount' => $amount,
            'paid_mpesa_receipt' => $receipt,
        ]);
        $this->audit->record('update', 'online_application', $applicationId, ['status' => 'paid', 'amount' => $amount, 'receipt' => $receipt]);
    }

    /** Expires applications whose deposit never came. Used by the hourly job. */
    public function expireDue(): int
    {
        $expired = $this->lookups->idFor('online_application_statuses', 'expired');
        $n = 0;
        foreach ($this->applications->dueToExpire(gmdate('Y-m-d H:i:s')) as $app) {
            $this->applications->updateAcrossSchools((int) $app['id'], ['online_application_status_id' => $expired]);
            $n++;
        }
        return $n;
    }

    // ---------------------------------------------------------------- internals

    private function requirePublished(): void
    {
        $school = $this->tenant->school();
        $settings = $this->pages->settingsOrDefaults();
        if (!$this->published($school, $settings)) {
            throw HttpException::notFound();
        }
    }

    /** The page shows when the school published it, the platform has not switched it off, and the school is working. */
    private function published(array $school, array $settings): bool
    {
        return (int) $settings['is_published'] === 1
            && (int) ($settings['platform_enabled'] ?? 1) === 1
            && in_array($school['status_code'], ['trial', 'active'], true);
    }

    /** Bots fill the hidden field; a filled honeypot pretends to succeed. @param array<string, mixed> $input */
    private function honeypot(array $input): void
    {
        if (trim((string) ($input['website'] ?? '')) !== '') {
            throw HttpException::notFound();
        }
    }
}
