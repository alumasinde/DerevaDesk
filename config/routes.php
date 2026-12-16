<?php

declare(strict_types=1);

use App\Controllers\HealthController;
use App\Core\Router;

// Every state-changing route is POST and gets the CSRF check from the kernel.
// `can:a|b` passes when the user holds any of the codes; services check branch scope again.
return static function (Router $r): void {
    $r->get('/health', [HealthController::class, 'show'], 'health');
};
