<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog;

use SimpleSAML\Configuration;
use Throwable;

/**
 * Configuration value object for the ucowatchdog module.
 */
final class WatchdogConfig
{
    /** @var string[] */
    public const DEFAULT_IGNORED_ERROR_CODES = [
        'NOSTATE',
        'NOTFOUND',
        'NOTFOUNDREASON',
        'METHODNOTALLOWED',
        'USERABORTED',
        'WRONGUSERPASS',
    ];

    /** @var string[] Exceptions without an error code; SimpleSAMLphp errors are ignored by code. */
    public const DEFAULT_IGNORED_EXCEPTIONS = [
        'Symfony\\Component\\HttpKernel\\Exception\\MethodNotAllowedHttpException',
        'SimpleSAML\\Error\\InvalidCredential',
    ];

    /**
     * @param string[] $ignoredErrorCodes
     * @param string[] $ignoredExceptions
     */
    public function __construct(
        public readonly string $dsn = '',
        public readonly string $environment = 'production',
        public readonly ?string $release = null,
        public readonly bool $sendDefaultPii = false,
        public readonly float $httpTimeout = 2.0,
        public readonly float $httpConnectTimeout = 1.0,
        public readonly string $innerLoggingHandler = 'file',
        public readonly int $logCaptureLevel = 3, // SimpleSAML\Logger::ERR
        public readonly int $maxLogEventsPerRequest = 5,
        public readonly int $breakerTtl = 60,
        public readonly ?string $breakerDir = null,
        public readonly array $ignoredErrorCodes = self::DEFAULT_IGNORED_ERROR_CODES,
        public readonly array $ignoredExceptions = self::DEFAULT_IGNORED_EXCEPTIONS,
    ) {
    }

    /**
     * Reads module_ucowatchdog.php, or the SENTRY_* environment variables when it is missing or empty.
     */
    public static function load(): self
    {
        $raw = self::fileOptions() ?? self::environmentOptions();
        $config = self::fromArray($raw);
        if ($config->breakerTtl <= 0 || $config->breakerDir !== null) {
            return $config;
        }

        try {
            $cacheDir = Configuration::getInstance()->getOptionalString('cachedir', null);
        } catch (Throwable) {
            return $config;
        }

        return self::fromArray(['breaker_dir' => $cacheDir] + $raw);
    }

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        $dsn = isset($raw['dsn']) && is_string($raw['dsn']) ? trim($raw['dsn']) : '';
        $environment = isset($raw['environment']) && is_string($raw['environment']) && trim($raw['environment']) !== ''
            ? trim($raw['environment'])
            : 'production';
        $release = isset($raw['release']) && is_string($raw['release']) && trim($raw['release']) !== ''
            ? trim($raw['release'])
            : null;
        $sendDefaultPii = isset($raw['send_default_pii']) ? (bool) $raw['send_default_pii'] : false;
        $httpTimeout = isset($raw['http_timeout']) && is_numeric($raw['http_timeout'])
            ? (float) $raw['http_timeout']
            : 2.0;
        $httpConnectTimeout = isset($raw['http_connect_timeout']) && is_numeric($raw['http_connect_timeout'])
            ? (float) $raw['http_connect_timeout']
            : 1.0;
        // An invalid value is kept so that WatchdogLoggingHandler rejects it
        $innerLoggingHandler = $raw['inner_logging_handler'] ?? 'file';
        $innerLoggingHandler = is_string($innerLoggingHandler)
            ? trim($innerLoggingHandler)
            : (string) json_encode($innerLoggingHandler);
        $logCaptureLevel = isset($raw['log_capture_level']) && is_int($raw['log_capture_level'])
            ? $raw['log_capture_level']
            : 3;
        $maxLogEventsPerRequest = isset($raw['max_log_events_per_request']) && is_int($raw['max_log_events_per_request'])
            ? max(0, $raw['max_log_events_per_request'])
            : 5;
        $breakerTtl = isset($raw['breaker_ttl']) && is_int($raw['breaker_ttl'])
            ? max(0, $raw['breaker_ttl'])
            : 60;
        $breakerDir = isset($raw['breaker_dir']) && is_string($raw['breaker_dir']) && trim($raw['breaker_dir']) !== ''
            ? trim($raw['breaker_dir'])
            : null;

        $ignoredErrorCodes = self::DEFAULT_IGNORED_ERROR_CODES;
        if (array_key_exists('ignored_error_codes', $raw) && is_array($raw['ignored_error_codes'])) {
            $ignoredErrorCodes = array_values(array_filter(
                array_map(static fn (mixed $v): string => is_string($v) ? strtoupper(trim($v)) : '', $raw['ignored_error_codes']),
                static fn (string $v): bool => $v !== '',
            ));
        }

        $ignoredExceptions = self::DEFAULT_IGNORED_EXCEPTIONS;
        if (array_key_exists('ignored_exceptions', $raw) && is_array($raw['ignored_exceptions'])) {
            $ignoredExceptions = array_values(array_filter(
                array_map(static fn (mixed $v): string => is_string($v) ? ltrim(trim($v), '\\') : '', $raw['ignored_exceptions']),
                static fn (string $v): bool => $v !== '',
            ));
        }

        return new self(
            dsn: $dsn,
            environment: $environment,
            release: $release,
            sendDefaultPii: $sendDefaultPii,
            httpTimeout: $httpTimeout,
            httpConnectTimeout: $httpConnectTimeout,
            innerLoggingHandler: $innerLoggingHandler,
            logCaptureLevel: $logCaptureLevel,
            maxLogEventsPerRequest: $maxLogEventsPerRequest,
            breakerTtl: $breakerTtl,
            breakerDir: $breakerDir,
            ignoredErrorCodes: $ignoredErrorCodes,
            ignoredExceptions: $ignoredExceptions,
        );
    }

    public function isEnabled(): bool
    {
        return $this->dsn !== '';
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function fileOptions(): ?array
    {
        try {
            $raw = Configuration::getOptionalConfig('module_ucowatchdog.php')->toArray();
        } catch (Throwable) {
            return null;
        }

        return $raw === [] ? null : $raw;
    }

    /**
     * @return array<string, mixed>
     */
    private static function environmentOptions(): array
    {
        $raw = [
            'dsn' => getenv('SENTRY_DSN') ?: '',
            'environment' => getenv('SENTRY_ENVIRONMENT') ?: 'production',
            'release' => getenv('SENTRY_RELEASE') ?: null,
        ];

        $ignoredCodes = getenv('SENTRY_IGNORED_ERROR_CODES');
        if ($ignoredCodes !== false && trim($ignoredCodes) !== '') {
            $raw['ignored_error_codes'] = array_values(array_filter(
                array_map('trim', explode(',', $ignoredCodes)),
            ));
        }

        return $raw;
    }
}
