<?php

declare(strict_types=1);

use SimpleSAML\Module\ucowatchdog\Logger\WatchdogLoggingHandler;
use SimpleSAML\Module\ucowatchdog\Watchdog;

/**
 * Reports Watchdog error-tracking configuration status on Admin -> Configuration.
 *
 * @param array{info: string[], errors: string[]} $hookinfo
 */
function ucowatchdog_hook_sanitycheck(array &$hookinfo): void
{
    $reporter = Watchdog::reporter();
    $config = $reporter->getConfig();

    $initError = $reporter->getInitError();

    if ($initError !== null) {
        $hookinfo['errors'][] = sprintf('[ucowatchdog] Error reporting initialization failed: %s', $initError);
    } elseif ($config->isEnabled()) {
        $hookinfo['info'][] = sprintf(
            '[ucowatchdog] Error reporting enabled (environment: %s)',
            $config->environment,
        );
    } else {
        $hookinfo['info'][] = '[ucowatchdog] Error reporting disabled (SENTRY_DSN / dsn is empty)';
    }

    $logging = WatchdogLoggingHandler::status();

    if ($logging['inner_logging_handler_error'] !== null) {
        $hookinfo['errors'][] = sprintf(
            '[ucowatchdog] Inner logging handler not usable, logging to %s instead: %s',
            $logging['logging_handler'] ?? 'none',
            $logging['inner_logging_handler_error'],
        );
    } elseif ($logging['inner_logging_handler'] !== null) {
        $hookinfo['info'][] = sprintf(
            '[ucowatchdog] Inner logging handler: %s',
            $logging['inner_logging_handler'],
        );
    } else {
        $hookinfo['info'][] = sprintf(
            '[ucowatchdog] Inner logging handler not in use (logging.handler is not WatchdogLoggingHandler but %s)',
            $logging['logging_handler'] ?? 'none',
        );
    }
}
