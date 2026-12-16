<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Repositories\AuditRepository;

final class AuditController
{
    public function __construct(private readonly Page $page, private readonly AuditRepository $audit)
    {
    }

    public function index(Request $request): Response
    {
        $type = $request->string('type');
        return $this->page->render('audit/index.twig', [
            'page' => $this->audit->list($type, $request->int('page', 1)),
            'types' => $this->audit->subjectTypes(),
            'nav' => 'audit',
        ], ['results' => 'audit/_table.twig']);
    }
}
