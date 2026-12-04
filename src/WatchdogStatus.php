<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog;

use SimpleSAML\Configuration;
use SimpleSAML\Module\ucowatchdog\Logger\WatchdogLoggingHandler;

/**
 * State of the module at one moment, for the diagnostics page and the sanity check.
 */
final class WatchdogStatus
{
    public const REPORTING_DISABLED = 'disabled';
    public const REPORTING_ENABLED = 'enabled';
    public const REPORTING_FAILED = 'failed';

    public const LOGGING_IN_USE = 'in_use';
    public const LOGGING_REJECTED = 'rejected';
    public const LOGGING_NOT_IN_USE = 'not_in_use';

    /**
     * @param self::REPORTING_* $reporting
     * @param ?string $reportingError only when reporting failed; never contains the DSN
     * @param bool $breakerNotShared a failed send would not pause other requests, or the pause could not be ended
     * @param self::LOGGING_* $logging
     * @param ?string $loggingHandler class SimpleSAMLphp logs to, whatever the logging state; null if it has none
     * @param ?string $innerLoggingHandler only when in use
     * @param ?string $loggingError only when the inner handler was rejected
     * @param string[] $ignoredErrorCodes
     * @param ?bool $errorReportingFormEnabled null when read without SimpleSAMLphp's configuration
     */
    private function __construct(
        public readonly string $reporting,
        public readonly ?string $reportingError,
        public readonly bool $breakerOpen,
        public readonly int $breakerTtl,
        public readonly bool $breakerNotShared,
        public readonly ?string $breakerDir,
        public readonly string $logging,
        public readonly ?string $loggingHandler,
        public readonly ?string $innerLoggingHandler,
        public readonly ?string $loggingError,
        public readonly string $environment,
        public readonly ?string $release,
        public readonly bool $sendDefaultPii,
        public readonly array $ignoredErrorCodes,
        public readonly ?bool $errorReportingFormEnabled,
    ) {
    }

    /**
     * Logs a debug line if SimpleSAMLphp has no logging handler yet, to make it create one.
     * That line can send a held error.
     */
    public static function read(WatchdogReporter $reporter, ?Configuration $sspConfig = null): self
    {
        $config = $reporter->getConfig();
        $logging = WatchdogLoggingHandler::status();
        // After status(): an error sent by its debug line can open the breaker
        $breakerOpen = $reporter->isBreakerOpen();

        return new self(
            reporting: match (true) {
                $reporter->getInitError() !== null => self::REPORTING_FAILED,
                $reporter->isEnabled() => self::REPORTING_ENABLED,
                default => self::REPORTING_DISABLED,
            },
            reportingError: $reporter->getInitError(),
            breakerOpen: $breakerOpen,
            breakerTtl: $config->breakerTtl,
            breakerNotShared: $reporter->cannotShareBreaker(),
            breakerDir: $config->breakerDir,
            logging: match (true) {
                $logging['inner_logging_handler_error'] !== null => self::LOGGING_REJECTED,
                $logging['inner_logging_handler'] !== null => self::LOGGING_IN_USE,
                default => self::LOGGING_NOT_IN_USE,
            },
            loggingHandler: $logging['logging_handler'],
            innerLoggingHandler: $logging['inner_logging_handler'],
            loggingError: $logging['inner_logging_handler_error'],
            environment: $config->environment,
            release: $config->release,
            sendDefaultPii: $config->sendDefaultPii,
            ignoredErrorCodes: $config->ignoredErrorCodes,
            errorReportingFormEnabled: $sspConfig?->getOptionalBoolean('errorreporting', true),
        );
    }
}
