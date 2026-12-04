<?php

declare(strict_types=1);

use SimpleSAML\Module\ucowatchdog\WatchdogReporter;

/**
 * Hook invoked by SimpleSAML\Error\ExceptionHandler::customExceptionHandler()
 * before rendering the error page.
 */
function ucowatchdog_hook_exception_handler(Throwable &$exception): void
{
    WatchdogReporter::handleException($exception);
}
