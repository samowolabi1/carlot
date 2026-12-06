<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Handler\FallbackGroupHandler;
use Monolog\Logger as Monolog;

/**
 * Log channel tap (single and daily): when storage/logs can't be written (wrong permissions, a full disk, a file created by
 * another user), the entry goes to PHP's own error log instead (cPanel's `error_log` file) rather than being lost, and
 * the failed write never turns a page into a 500.
 */
final class FallBackToPhpErrorLog
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();
        if (! $monolog instanceof Monolog || $monolog->getHandlers() === []) {
            return;
        }

        $monolog->setHandlers([new FallbackGroupHandler([...$monolog->getHandlers(), new ErrorLogHandler])]);
    }
}
