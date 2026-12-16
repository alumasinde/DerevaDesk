<?php

declare(strict_types=1);

namespace App\Core;

use Monolog\Handler\NullHandler;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;

final class Logging
{
    public static function create(Config $config, LogContext $context, string $basePath): Logger
    {
        $logger = new Logger('app');
        if ($config->string('APP_ENV') === 'testing') {
            $logger->pushHandler(new NullHandler());
        } else {
            $logger->pushHandler(new RotatingFileHandler($basePath . '/storage/logs/app.log', 30, $config->debug() ? Level::Debug : Level::Info));
        }
        $logger->pushProcessor(static function (LogRecord $record) use ($context): LogRecord {
            return $record->with(extra: $record->extra + [
                'ref' => $context->reference,
                'school' => $context->schoolId,
                'user' => $context->userId,
            ]);
        });
        return $logger;
    }
}
