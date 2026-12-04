<?php

declare(strict_types=1);

use SimpleSAML\Module\ucowatchdog\Watchdog;
use SimpleSAML\Module\ucowatchdog\WatchdogStatus;

/**
 * Reports Watchdog error-tracking configuration status on Admin -> Configuration.
 *
 * @param array{info: string[], errors: string[]} $hookinfo
 */
function ucowatchdog_hook_sanitycheck(array &$hookinfo): void
{
    $status = WatchdogStatus::read(Watchdog::reporter());

    match ($status->reporting) {
        WatchdogStatus::REPORTING_FAILED => $hookinfo['errors'][] = sprintf(
            '[ucowatchdog] Error reporting initialization failed: %s',
            $status->reportingError,
        ),
        WatchdogStatus::REPORTING_ENABLED => $hookinfo['info'][] = sprintf(
            '[ucowatchdog] Error reporting enabled (environment: %s)',
            $status->environment,
        ),
        WatchdogStatus::REPORTING_DISABLED =>
            $hookinfo['info'][] = '[ucowatchdog] Error reporting disabled (SENTRY_DSN / dsn is empty)',
    };

    if ($status->breakerNotShared) {
        $hookinfo['errors'][] = '[ucowatchdog] The pause after a failed send does not work properly: '
            . ($status->breakerDir === null
                ? 'the circuit breaker has no directory (neither breaker_dir nor cachedir is set)'
                : sprintf(
                    'the circuit breaker directory %s, or the marker file in it, is not writable',
                    $status->breakerDir,
                ));
    }

    match ($status->logging) {
        WatchdogStatus::LOGGING_REJECTED => $hookinfo['errors'][] = sprintf(
            '[ucowatchdog] Inner logging handler not usable, logging to %s instead: %s',
            $status->loggingHandler ?? 'none',
            $status->loggingError,
        ),
        WatchdogStatus::LOGGING_IN_USE => $hookinfo['info'][] = sprintf(
            '[ucowatchdog] Inner logging handler: %s',
            $status->innerLoggingHandler,
        ),
        WatchdogStatus::LOGGING_NOT_IN_USE => $hookinfo['info'][] = sprintf(
            '[ucowatchdog] Inner logging handler not in use (logging.handler is not WatchdogLoggingHandler but %s)',
            $status->loggingHandler ?? 'none',
        ),
    };
}
