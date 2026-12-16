<?php

declare(strict_types=1);

// Shared setup for the bin/ scripts: a kernel and a container with a CLI request.

use App\Core\Container;
use App\Core\Kernel;
use App\Core\Request;
use App\Core\Session;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

return static function () use ($basePath): Container {
    $kernel = Kernel::create($basePath);
    $session = [];
    return $kernel->container(new Request('CLI', '/', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']), new Session($session));
};
