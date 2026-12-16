<?php

declare(strict_types=1);

use App\Core\Kernel;
use App\Core\Request;
use App\Core\Session;

// Let PHP's built-in server (php -S) serve real files such as CSS and JS.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH))) {
    return false;
}

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$kernel = Kernel::create($basePath);
Session::startNative($kernel->config);
$session = new Session();
$kernel->handle(Request::fromGlobals(), $session)->send();
