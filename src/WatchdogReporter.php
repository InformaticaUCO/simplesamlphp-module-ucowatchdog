<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog;

use Closure;
use Sentry\Breadcrumb;
use Sentry\Client;
use Sentry\ClientBuilder;
use Sentry\Dsn;
use Sentry\Event;
use Sentry\HttpClient\HttpClient;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\Integration\ErrorListenerIntegration;
use Sentry\Integration\ExceptionListenerIntegration;
use Sentry\SentrySdk;
use Sentry\Severity;
use Sentry\State\Scope;
use Sentry\Transport\TransportInterface;
use SimpleSAML\Configuration;
use SimpleSAML\Logger;
use SimpleSAML\Module\ucowatchdog\Logger\LogLineParser;
use SimpleSAML\Module\ucowatchdog\Transport\BreakerHttpClient;
use SimpleSAML\Module\ucowatchdog\Transport\CircuitBreaker;
use SimpleSAML\Module\ucowatchdog\Transport\DeferredTransport;
use SimpleSAML\Session;
use Throwable;

use function Sentry\addBreadcrumb;
use function Sentry\captureException;
use function Sentry\captureMessage;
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

    /**
     * Error-level log entry waiting for its backtrace lines before being sent.
     *
     * @var array{level: int, message: string, trackId: ?string, backtrace: string[]}|null
     */
    private static ?array $pendingLog = null;

    private static int $logEventsSent = 0;

    private static bool $shutdownFlushRegistered = false;

    private static ?CircuitBreaker $breaker = null;

    private static ?DeferredTransport $transport = null;

    private static ?string $initError = null;

    private const MAX_BACKTRACE_LINES = 100;

    public static function init(
        ?WatchdogConfig $overrideConfig = null,
        ?TransportInterface $transport = null,
        ?HttpClientInterface $httpClient = null,
        ?Closure $finishResponse = null,
    ): void {
        if (self::$initialized) {
            return;
        }
        self::$initialized = true;

        $config = $overrideConfig ?? self::loadConfig();
        self::$config = $config;

        if (!$config->isEnabled()) {
            return;
        }

        self::$breaker = new CircuitBreaker(
            $config->breakerTtl > 0 ? ($config->breakerDir ?? self::sspCacheDir()) : null,
            $config->breakerTtl,
            $config->dsn,
        );

        self::$inReporterCall = true;
        try {
            // The SDK silently drops an invalid DSN; parsing it here surfaces the reason
            Dsn::createFromString($config->dsn);

            $options = [
                'dsn' => $config->dsn,
                'environment' => $config->environment,
                'send_default_pii' => $config->sendDefaultPii,
                'http_timeout' => $config->httpTimeout,
                'http_connect_timeout' => $config->httpConnectTimeout,
                'http_client' => new BreakerHttpClient(
                    $httpClient ?? new HttpClient(Client::SDK_IDENTIFIER, Client::SDK_VERSION),
                    self::$breaker,
                    static function () use ($config): void {
                        try {
                            Logger::warning(sprintf(
                                'ucowatchdog: collector unreachable, sending paused for %d s',
                                $config->breakerTtl,
                            ));
                        } catch (Throwable) {
                            // Never let the notice break the request
                        }
                    },
                ),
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
                'before_send' => static function (Event $event): Event {
                    return self::scrubEvent($event);
                },
            ];

            if ($config->release !== null) {
                $options['release'] = $config->release;
            }

            $finishResponse ??= self::finishResponseFunction();
            if ($finishResponse !== null) {
                register_shutdown_function(static function (): void {
                    // Registered from within shutdown to run after the functions that can still capture
                    register_shutdown_function(self::drain(...));
                });
            }

            // What Sentry\init() does, with the SDK's own transport behind the queue
            $builder = ClientBuilder::create($options);
            self::$transport = new DeferredTransport(
                $transport ?? $builder->getTransport(),
                $finishResponse === null ? null : static function () use ($finishResponse): void {
                    $finishResponse();
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        // The native session lock would hold the user's next request until the sends end
                        session_write_close();
                    }
                },
            );
            SentrySdk::init()->bindClient($builder->setTransport(self::$transport)->getClient());
        } catch (Throwable $e) {
            // Never let error-tracker initialization break authentication
            self::$initError = str_replace($config->dsn, '<dsn>', $e->getMessage());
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
        return self::getConfig()->isEnabled() && self::$initError === null;
    }

    public static function getInitError(): ?string
    {
        self::getConfig();

        return self::$initError;
    }

    public static function isBreakerOpen(): bool
    {
        self::getConfig();

        return self::$breaker?->isOpen() ?? false;
    }

    public static function resetBreaker(): void
    {
        self::getConfig();
        self::$breaker?->reset();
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

        self::flushPendingLog();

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
     * Called from WatchdogLoggingHandler::log() with the raw (unformatted) message.
     */
    public static function handleLog(int $level, string $message, ?string $trackId = null): void
    {
        if (!self::isEnabled() || self::$inReporterCall) {
            return;
        }

        if (LogLineParser::isBacktraceLine($message)) {
            if (self::$pendingLog !== null && count(self::$pendingLog['backtrace']) < self::MAX_BACKTRACE_LINES) {
                self::$pendingLog['backtrace'][] = $message;
            }
            return;
        }

        self::flushPendingLog();

        if ($level <= self::getConfig()->logCaptureLevel && !self::$exceptionHandled) {
            // Held until the next unrelated line (or shutdown) so that the
            // backtrace SimpleSAMLphp logs line by line travels in the same event.
            self::$pendingLog = ['level' => $level, 'message' => $message, 'trackId' => $trackId, 'backtrace' => []];
            self::registerShutdownFlush();
            return;
        }

        self::addLogBreadcrumb($level, $message);
    }

    public static function flushPendingLog(): void
    {
        $pending = self::$pendingLog;
        if ($pending === null || self::$inReporterCall) {
            return;
        }
        self::$pendingLog = null;

        if (self::$logEventsSent < self::getConfig()->maxLogEventsPerRequest) {
            self::$inReporterCall = true;
            try {
                self::$logEventsSent++;
                withScope(static function (Scope $scope) use ($pending): void {
                    $scope->setTag('source', 'logger');
                    if ($pending['trackId'] !== null) {
                        $scope->setTag('track_id', $pending['trackId']);
                    }
                    if ($pending['backtrace'] !== []) {
                        $scope->setContext('log', ['backtrace' => $pending['backtrace']]);
                    }
                    captureMessage($pending['message'], self::mapSeverity($pending['level']));
                });
            } catch (Throwable) {
                // Never disrupt logging
            } finally {
                self::$inReporterCall = false;
            }
        }

        self::addLogBreadcrumb($pending['level'], $pending['message']);
    }

    /**
     * Sends what was captured during the request, once the response is finished.
     *
     * @internal runs at shutdown; public for the tests
     */
    public static function drain(): void
    {
        self::flushPendingLog();

        // Not skipped when a fatal error left the flag set. The breaker's warning must not become an event
        self::$inReporterCall = true;
        try {
            self::$transport?->drain();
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
        self::$pendingLog = null;
        self::$logEventsSent = 0;
        self::$breaker = null;
        self::$transport = null;
        self::$initError = null;
    }

    private static function addLogBreadcrumb(int $level, string $message): void
    {
        $breadcrumbLevel = self::mapBreadcrumbLevel($level);
        if ($breadcrumbLevel === null) {
            return;
        }

        self::$inReporterCall = true;
        try {
            addBreadcrumb(new Breadcrumb($breadcrumbLevel, Breadcrumb::TYPE_DEFAULT, 'simplesamlphp', $message));
        } catch (Throwable) {
            // Never disrupt logging
        } finally {
            self::$inReporterCall = false;
        }
    }

    private static function registerShutdownFlush(): void
    {
        if (self::$shutdownFlushRegistered) {
            return;
        }
        self::$shutdownFlushRegistered = true;

        register_shutdown_function(static function (): void {
            // Reset first: entries logged later during shutdown register a new flush
            self::$shutdownFlushRegistered = false;
            self::flushPendingLog();
        });
    }

    private static function finishResponseFunction(): ?Closure
    {
        foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $function) {
            if (function_exists($function)) {
                return $function(...);
            }
        }

        return null;
    }

    private static function loadConfig(): WatchdogConfig
    {
        try {
            $moduleConfig = Configuration::getOptionalConfig('module_ucowatchdog.php');
            $raw = $moduleConfig->toArray();
            if ($raw !== []) {
                return WatchdogConfig::fromArray($raw);
            }
        } catch (Throwable) {
            // Fall back to standard environment variables if SSP config is unavailable
        }

        $ignoredCodesEnv = getenv('SENTRY_IGNORED_ERROR_CODES');
        $raw = [
            'dsn' => getenv('SENTRY_DSN') ?: '',
            'environment' => getenv('SENTRY_ENVIRONMENT') ?: 'production',
            'release' => getenv('SENTRY_RELEASE') ?: null,
        ];

        if ($ignoredCodesEnv !== false && trim($ignoredCodesEnv) !== '') {
            $raw['ignored_error_codes'] = array_values(array_filter(
                array_map('trim', explode(',', $ignoredCodesEnv)),
            ));
        }

        return WatchdogConfig::fromArray($raw);
    }

    private static function sspCacheDir(): ?string
    {
        try {
            return Configuration::getInstance()->getOptionalString('cachedir', null);
        } catch (Throwable) {
            return null;
        }
    }

    private static function safeGetTrackId(): ?string
    {
        try {
            $session = Session::getSessionFromRequest();
            $trackId = $session->getTrackID();
            if ($trackId !== '' && $trackId !== Logger::NO_TRACKID) {
                return $trackId;
            }
        } catch (Throwable) {
            // Session may not be available (e.g. CriticalConfigurationError or DB down)
        }

        return null;
    }

    private static function scrubEvent(Event $event): Event
    {
        $request = $event->getRequest();
        if ($request !== []) {
            if (isset($request['headers']) && is_array($request['headers'])) {
                $request['headers'] = SamlErrorClassifier::scrubArray($request['headers']);
            }
            if (isset($request['data'])) {
                $request['data'] = SamlErrorClassifier::scrubBody($request['data']);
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
