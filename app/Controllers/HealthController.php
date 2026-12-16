<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use Throwable;

/** GET /health for the uptime monitor: 200 when the database answers. */
final class HealthController
{
    public function __construct(private readonly Database $db)
    {
    }

    public function show(Request $request): Response
    {
        try {
            $ok = (int) $this->db->value('SELECT 1') === 1;
        } catch (Throwable) {
            $ok = false;
        }
        return Response::json(['status' => $ok ? 'ok' : 'down', 'time' => gmdate('c')], $ok ? 200 : 503)
            ->withHeader('Cache-Control', 'no-store');
    }
}
