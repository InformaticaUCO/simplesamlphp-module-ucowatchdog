<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog;

use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\Integration\ErrorListenerIntegration;
use Sentry\Integration\ExceptionListenerIntegration;
use Sentry\Severity;
use Sentry\State\Scope;
use SimpleSAML\Configuration;
use SimpleSAML\Logger;
use SimpleSAML\Session;
use Throwable;

use function Sentry\addBreadcrumb;
use function Sentry\captureException;
use function Sentry\captureMessage;
use function Sentry\init;
use function Sentry\withScope;

/**
 * Central coordinator for GlitchTip/Sentry initialization, exception capture,
 * breadcrumbs, log-level error forwarding, and deduplication.
 */
final class WatchdogReporter
{
    private static bool $initialized = false;

    private static ?WatchdogConfig $config = null;

    /**
     * Set to true once hook_exception_handler has processed an uncaught exception
     * so that Error::show()'s subsequent Logger::error() calls do not duplicate
     * (or leak ignored) exceptions into GlitchTip/Sentry.
     */
    private static bool $exceptionHandled = false;

    /**
     * Guards against infinite recursion if transport itself triggers a PHP
     * warning or SimpleSAMLphp log call.
     */
    private static bool $inReporterCall = false;

    public static function init(?WatchdogConfig $overrideConfig = null): void
    {
        if (self::$initialized) {
            return;
        }
        self::$initialized = true;

        $config = $overrideConfig ?? self::loadConfig();
        self::$config = $config;

        if (!$config->isEnabled() || !function_exists('Sentry\\init')) {
            return;
        }

        self::$inReporterCall = true;
        try {
            $options = [
                'dsn' => $config->dsn,
                'environment' => $config->environment,
                'traces_sample_rate' => $config->tracesSampleRate,
                'send_default_pii' => $config->sendDefaultPii,
                'http_timeout' => $config->httpTimeout,
                'http_connect_timeout' => $config->httpConnectTimeout,
                'integrations' => static function (array $integrations): array {
                    // SimpleSAMLphp has its own ExceptionHandler (hook_exception_handler)
                    // and ErrorHandler (which logs via Logger::error). Disabling the SDK's
                    // built-in exception/error listeners avoids duplicate reports and
                    // ensures our SAML noise filter is respected, while keeping
                    // FatalErrorListenerIntegration for fatal PHP shutdown errors.
                    return array_values(array_filter(
                        $integrations,
                        static fn (object $integration): bool =>
                            !$integration instanceof ExceptionListenerIntegration
                            && !$integration instanceof ErrorListenerIntegration,
                    ));
                },
                'before_send' => static function (Event $event): ?Event {
                    return self::scrubEvent($event);
                },
            ];

            if ($config->release !== null) {
                $options['release'] = $config->release;
            }

            init($options);
        } catch (Throwable) {
            // Never let error-tracker initialization break authentication
        } finally {
            self::$inReporterCall = false;
        }
    }

    public static function getConfig(): WatchdogConfig
    {
        if (!self::$initialized) {
            self::init();
        }

        return self::$config ?? new WatchdogConfig();
    }

    public static function isEnabled(): bool
    {
        return self::getConfig()->isEnabled() && function_exists('Sentry\\captureException');
    }

    public static function isExceptionHandled(): bool
    {
        return self::$exceptionHandled;
    }

    /**
     * Called from ucowatchdog_hook_exception_handler().
     */
    public static function handleException(Throwable $exception): void
    {
        self::init();

        // Mark handled immediately (even if ignored) so Error::show()'s
        // subsequent Logger::error() call will not emit a duplicate or leak noise.
        self::$exceptionHandled = true;

        if (!self::isEnabled() || self::$inReporterCall) {
            return;
        }

        $config = self::getConfig();
        if (SamlErrorClassifier::shouldIgnore($exception, $config)) {
            return;
        }

        self::$inReporterCall = true;
        try {
            $trackId = self::safeGetTrackId();
            $context = SamlErrorClassifier::extractContext($exception, $trackId, $_GET);

            withScope(static function (Scope $scope) use ($exception, $context): void {
                $scope->setTag('source', 'exception_handler');
                foreach ($context['tags'] as $key => $value) {
                    $scope->setTag($key, $value);
                }
                if ($context['extra'] !== []) {
                    $scope->setContext('saml', $context['extra']);
                }

                captureException($exception);
            });
        } catch (Throwable) {
            // Never disrupt SimpleSAMLphp's error page rendering
        } finally {
            self::$inReporterCall = false;
        }
    }

    /**
     * Called from WatchdogLoggingHandler::log().
     */
    public static function handleLog(int $level, string $formattedMessage): void
    {
        if (!self::isEnabled() || self::$inReporterCall) {
            return;
        }

        if (SamlErrorClassifier::isStatLogLine($formattedMessage)) {
            return;
        }

        $config = self::getConfig();

        self::$inReporterCall = true;
        try {
            $breadcrumbLevel = self::mapBreadcrumbLevel($level);
            if ($breadcrumbLevel !== null) {
                addBreadcrumb(new Breadcrumb(
                    $breadcrumbLevel,
                    Breadcrumb::TYPE_DEFAULT,
                    'simplesamlphp',
                    $formattedMessage,
                ));
            }

            if ($level <= $config->logCaptureLevel && !self::$exceptionHandled) {
                $severity = self::mapSeverity($level);
                $trackId = SamlErrorClassifier::extractTrackIdFromLogLine($formattedMessage);

                withScope(static function (Scope $scope) use ($formattedMessage, $severity, $trackId): void {
                    $scope->setTag('source', 'logger');
                    if ($trackId !== null) {
                        $scope->setTag('track_id', $trackId);
                    }
                    captureMessage($formattedMessage, $severity);
                });
            }
        } catch (Throwable) {
            // Never disrupt logging
        } finally {
            self::$inReporterCall = false;
        }
    }

    /**
     * Reset static state (intended for unit tests).
     */
    public static function resetForTests(): void
    {
        self::$initialized = false;
        self::$config = null;
        self::$exceptionHandled = false;
        self::$inReporterCall = false;
    }

    private static function loadConfig(): WatchdogConfig
    {
        try {
            if (class_exists(Configuration::class)) {
                $moduleConfig = Configuration::getOptionalConfig('module_ucowatchdog.php');
                $raw = $moduleConfig->toArray();
                if ($raw !== []) {
                    return WatchdogConfig::fromArray($raw);
                }
            }
        } catch (Throwable) {
            // Fall back to standard environment variables if SSP config is unavailable
        }

        $ignoredCodesEnv = getenv('SENTRY_IGNORED_ERROR_CODES');
        $raw = [
            'dsn' => getenv('SENTRY_DSN') ?: '',
            'environment' => getenv('SENTRY_ENVIRONMENT') ?: 'production',
            'release' => getenv('SENTRY_RELEASE') ?: null,
            'traces_sample_rate' => getenv('SENTRY_TRACES_SAMPLE_RATE') ?: 0.0,
        ];

        if ($ignoredCodesEnv !== false && trim($ignoredCodesEnv) !== '') {
            $raw['ignored_error_codes'] = array_values(array_filter(
                array_map('trim', explode(',', $ignoredCodesEnv)),
            ));
        }

        return WatchdogConfig::fromArray($raw);
    }

    private static function safeGetTrackId(): ?string
    {
        try {
            if (class_exists(Session::class)) {
                $session = Session::getSessionFromRequest();
                $trackId = $session->getTrackID();
                if ($trackId !== '' && $trackId !== Logger::NO_TRACKID) {
                    return $trackId;
                }
            }
        } catch (Throwable) {
            // Session may not be available (e.g. CriticalConfigurationError or DB down)
        }

        return null;
    }

    private static function scrubEvent(Event $event): Event
    {
        $request = $event->getRequest();
        if (is_array($request) && $request !== []) {
            if (isset($request['headers']) && is_array($request['headers'])) {
                $request['headers'] = SamlErrorClassifier::scrubArray($request['headers']);
            }
            if (isset($request['data']) && is_array($request['data'])) {
                $request['data'] = SamlErrorClassifier::scrubArray($request['data']);
            }
            if (isset($request['cookies'])) {
                $request['cookies'] = [];
            }
            $event->setRequest($request);
        }

        return $event;
    }

    private static function mapSeverity(int $level): Severity
    {
        return match (true) {
            $level <= Logger::CRIT => Severity::fatal(),
            $level === Logger::ERR => Severity::error(),
            $level === Logger::WARNING => Severity::warning(),
            $level === Logger::NOTICE, $level === Logger::INFO => Severity::info(),
            default => Severity::debug(),
        };
    }

    private static function mapBreadcrumbLevel(int $level): ?string
    {
        return match (true) {
            $level <= Logger::CRIT => Breadcrumb::LEVEL_FATAL,
            $level === Logger::ERR => Breadcrumb::LEVEL_ERROR,
            $level === Logger::WARNING => Breadcrumb::LEVEL_WARNING,
            $level === Logger::NOTICE, $level === Logger::INFO => Breadcrumb::LEVEL_INFO,
            default => null,
        };
    }
}
