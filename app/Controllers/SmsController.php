<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\LookupRepository;
use App\Repositories\SmsLogRepository;
use App\Services\SettingsService;
use App\Support\LocalTime;

/** The SMS log with this month's cost, and the SMS receipt and reminder settings. */
final class SmsController
{
    public function __construct(
        private readonly Page $page,
        private readonly SmsLogRepository $log,
        private readonly LookupRepository $lookups,
        private readonly SettingsService $settings,
        private readonly LocalTime $time,
    ) {
    }

    public function index(Request $request): Response
    {
        $type = $request->string('type');
        $status = $request->string('status');
        [$from, $to] = $this->time->dayRangeUtc($this->time->monthStart(), $this->time->today());
        return $this->page->render('sms/index.twig', [
            'page' => $this->log->list([
                'q' => $request->string('q'),
                'type' => ctype_digit($type) ? (int) $type : null,
                'status' => ctype_digit($status) ? (int) $status : null,
            ], $request->int('page', 1)),
            'month' => $this->log->totalsBetween($from, $to),
            'typeOptions' => $this->lookups->options('sms_types'),
            'statusOptions' => $this->lookups->options('sms_statuses'),
            'nav' => 'sms',
        ], ['results' => 'sms/_table.twig']);
    }

    public function editSettings(Request $request): Response
    {
        return $this->page->render('sms/settings.twig', ['settings' => $this->settings->all(), 'nav' => 'settings']);
    }

    public function updateSettings(Request $request): Response
    {
        try {
            $this->settings->updateSms($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'sms/settings.twig', ['settings' => $this->settings->all(), 'nav' => 'settings'], $e);
        }
        return $this->page->redirect($request, 'sms.settings', [], 'SMS settings saved.');
    }
}
