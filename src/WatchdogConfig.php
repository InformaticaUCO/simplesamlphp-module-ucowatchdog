<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog;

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

    /** @var string[] */
    public const DEFAULT_IGNORED_EXCEPTIONS = [
        'Symfony\\Component\\HttpKernel\\Exception\\MethodNotAllowedHttpException',
        'SimpleSAML\\Error\\InvalidCredential',
        'SimpleSAML\\Error\\UserAborted',
        'SimpleSAML\\Error\\NoState',
        'SimpleSAML\\Error\\NotFound',
        'SimpleSAML\\Error\\MethodNotAllowed',
    ];

    /** @var string[] */
    public const SENSITIVE_KEYS = [
        'password',
        'passwd',
        'pass',
        'secret',
        'token',
        'authorization',
        'cookie',
        'set-cookie',
        'samlresponse',
        'php_auth_pw',
        'simplesamlsessionid',
        'simplesamlauthtoken',
        'state',
        'authstate',
    ];

    /**
     * Request body fields whose value is sent; any other value may be a credential.
     *
     * @var string[]
     */
    public const BODY_ALLOWED_KEYS = [
        'samlrequest',
        'relaystate',
        'username',
    ];

    /**
     * @param string[] $ignoredErrorCodes
     * @param string[] $ignoredExceptions
     */
    public function __construct(
        public readonly string $dsn = '',
        public readonly string $environment = 'production',
        public readonly ?string $release = null,
        public readonly float $tracesSampleRate = 0.0,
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
        $tracesSampleRate = isset($raw['traces_sample_rate']) && is_numeric($raw['traces_sample_rate'])
            ? (float) $raw['traces_sample_rate']
            : 0.0;
        $sendDefaultPii = isset($raw['send_default_pii']) ? (bool) $raw['send_default_pii'] : false;
        $httpTimeout = isset($raw['http_timeout']) && is_numeric($raw['http_timeout'])
            ? (float) $raw['http_timeout']
            : 2.0;
        $httpConnectTimeout = isset($raw['http_connect_timeout']) && is_numeric($raw['http_connect_timeout'])
            ? (float) $raw['http_connect_timeout']
            : 1.0;
        $innerLoggingHandler = isset($raw['inner_logging_handler']) && is_string($raw['inner_logging_handler']) && trim($raw['inner_logging_handler']) !== ''
            ? trim($raw['inner_logging_handler'])
            : 'file';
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
            tracesSampleRate: $tracesSampleRate,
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
}
