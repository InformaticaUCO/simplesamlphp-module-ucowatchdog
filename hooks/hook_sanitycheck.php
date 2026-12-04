<?php

declare(strict_types=1);

use SimpleSAML\Module\ucowatchdog\WatchdogReporter;

/**
 * Reports Watchdog error-tracking configuration status on Admin -> Configuration.
 *
 * @param array{info: string[], errors: string[]} $hookinfo
 */
function ucowatchdog_hook_sanitycheck(array &$hookinfo): void
{
    $config = WatchdogReporter::getConfig();

    $initError = WatchdogReporter::getInitError();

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
}
