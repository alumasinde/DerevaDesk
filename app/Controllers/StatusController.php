<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\StatusService;

/** The public status page and its JSON, open to anyone, even in maintenance. */
final class StatusController
{
    public function __construct(
        private readonly Page $page,
        private readonly StatusService $status,
    ) {
    }

    public function show(Request $request): Response
    {
        // The page carries the session's form token, so shared caches must not keep it.
        return $this->page->render('status/show.twig', ['status' => $this->status->page()])
            ->withHeader('Cache-Control', 'no-cache, private');
    }

    public function json(Request $request): Response
    {
        $page = $this->status->page();
        return Response::json([
            'status' => $page['overall'],
            'checked_at' => gmdate('c', (int) strtotime($page['checked_at'] . ' UTC')),
            'components' => array_map(static fn (array $c): array => [
                'code' => $c['code'],
                'name' => $c['name'],
                'status' => $c['level'],
                'detail' => $c['detail'],
                'uptime_30_days' => $c['uptime'],
            ], $page['components']),
            'incidents' => array_map(static fn (array $i): array => [
                'title' => $i['title'],
                'body' => $i['body'],
                'component' => $i['component_code'],
                'impact' => $i['level_code'],
                'state' => $i['state_code'],
                'started_at' => gmdate('c', (int) strtotime($i['started_at'] . ' UTC')),
                'resolved_at' => $i['resolved_at'] === null ? null : gmdate('c', (int) strtotime($i['resolved_at'] . ' UTC')),
            ], $page['incidents']),
        ])->withHeader('Cache-Control', 'public, max-age=30')->withHeader('Access-Control-Allow-Origin', '*');
    }
}
