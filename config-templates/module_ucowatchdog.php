<?php

/**
 * Configuration template for the ucowatchdog module (GlitchTip / Sentry SDK).
 *
 * Copy this file to your SimpleSAMLphp config directory as `module_ucowatchdog.php`.
 * When `dsn` (or `SENTRY_DSN`) is empty, the module stays inactive and the
 * logging handler delegates directly to the configured inner handler.
 */

$ignoredCodesEnv = getenv('SENTRY_IGNORED_ERROR_CODES');
$ignoredErrorCodes = ($ignoredCodesEnv !== false && trim($ignoredCodesEnv) !== '')
    ? array_values(array_filter(array_map('trim', explode(',', $ignoredCodesEnv))))
    : \SimpleSAML\Module\ucowatchdog\WatchdogConfig::DEFAULT_IGNORED_ERROR_CODES;

$config = [
    // GlitchTip or Sentry DSN (empty = disabled)
    'dsn' => (string) (getenv('SENTRY_DSN') ?: ''),

    // Environment name reported with events (e.g. production, staging, development)
    'environment' => (string) (getenv('SENTRY_ENVIRONMENT') ?: 'production'),

    // Optional release identifier (e.g. my-idp@1.2.3)
    'release' => getenv('SENTRY_RELEASE') ?: null,

    // Keep PII disabled by default on an Identity Provider
    'send_default_pii' => false,

    // Short HTTP timeouts: a slow collector keeps the worker busy this long per event and,
    // outside PHP-FPM/LiteSpeed (where events are sent after the response), the user waiting
    'http_timeout' => 2.0,
    'http_connect_timeout' => 1.0,

    // Where logs are written: the value 'logging.handler' had in config.php before it was
    // replaced with WatchdogLoggingHandler ('syslog' if it was not set, SimpleSAMLphp's default).
    // Options: 'file', 'syslog', 'errorlog', 'stderr' or a class name. If this option is not
    // set, logs go to a file. An invalid value sends them to PHP's error_log.
    'inner_logging_handler' => 'file',

    // Minimum SimpleSAML\Logger level forwarded as standalone messages
    // (ERR = 3 captures ERR, CRIT, ALERT, EMERG; lower levels are recorded as breadcrumbs)
    'log_capture_level' => \SimpleSAML\Logger::ERR,

    // Cap on log-originated events per request: bounds the time a burst of errors keeps
    // the worker sending (and the user waiting, outside PHP-FPM/LiteSpeed).
    'max_log_events_per_request' => 5,

    // Seconds without sending after a failed send (network error, timeout or 5xx),
    // shared by all requests. 0 limits the pause to the failing request.
    'breaker_ttl' => 60,

    // Directory for the breaker marker file (null = SimpleSAMLphp 'cachedir').
    // If it is not writable the pause only covers the failing request.
    'breaker_dir' => null,

    // SimpleSAMLphp error codes treated as client noise (not sent).
    // Remove a code to report that error.
    'ignored_error_codes' => $ignoredErrorCodes,

    // Exception classes (and subclasses) to ignore, for exceptions without an error code
    'ignored_exceptions' => \SimpleSAML\Module\ucowatchdog\WatchdogConfig::DEFAULT_IGNORED_EXCEPTIONS,
];
