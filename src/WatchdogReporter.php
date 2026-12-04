<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog;

use Closure;
use ErrorException;
use Sentry\Client;
use Sentry\ClientBuilder;
use Sentry\Dsn;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Sentry\ExceptionMechanism;
use Sentry\HttpClient\HttpClient;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\Integration\ErrorListenerIntegration;
use Sentry\Integration\ExceptionListenerIntegration;
use Sentry\SentrySdk;
use Sentry\Severity;
use Sentry\State\Scope;
use Sentry\Transport\TransportInterface;
use SimpleSAML\Error\UnserializableException;
use SimpleSAML\Logger;
use SimpleSAML\Module\ucowatchdog\Logger\LogCapture;
use SimpleSAML\Module\ucowatchdog\Logger\SentryLogSink;
use SimpleSAML\Module\ucowatchdog\Transport\BreakerHttpClient;
use SimpleSAML\Module\ucowatchdog\Transport\CircuitBreaker;
use SimpleSAML\Module\ucowatchdog\Transport\DeferredTransport;
use SimpleSAML\Module\ucowatchdog\Transport\FailureOutcome;
use SimpleSAML\Session;
use Throwable;

use function Sentry\captureEvent;
use function Sentry\withScope;

/**
 * GlitchTip/Sentry client of one request: exception capture and forwarding of
 * log lines to LogCapture. Watchdog::reporter() holds the one in use.
 */
final class WatchdogReporter
{
    private readonly LogCapture $logCapture;

    /**
     * Guards against infinite recursion if transport itself triggers a PHP
     * warning or SimpleSAMLphp log call.
     */
    private bool $inReporterCall = false;

    private bool $shutdownFlushRegistered = false;

    private ?CircuitBreaker $breaker = null;

    private ?DeferredTransport $transport = null;

    private ?string $initError = null;

    /**
     * @param ?Closure $finishResponse ends the response before the events are sent; null to use what the SAPI offers
     */
    public function __construct(
        private readonly WatchdogConfig $config,
        ?TransportInterface $transport = null,
        ?HttpClientInterface $httpClient = null,
        ?Closure $finishResponse = null,
    ) {
        $this->logCapture = new LogCapture(
            new SentryLogSink(),
            $config->logCaptureLevel,
            $config->maxLogEventsPerRequest,
        );

        if (!$config->isEnabled()) {
            return;
        }

        $breaker = new CircuitBreaker($config->breakerDir, $config->breakerTtl, $config->dsn);
        $this->breaker = $breaker;

        // Never let error-tracker initialization break authentication
        $error = $this->guarded(fn () => $this->bindClient($breaker, $transport, $httpClient, $finishResponse));
        if ($error !== null) {
            $this->initError = str_replace($config->dsn, '<dsn>', $error->getMessage());
        }
    }

    public function getConfig(): WatchdogConfig
    {
        return $this->config;
    }

    public function isEnabled(): bool
    {
        return $this->config->isEnabled() && $this->initError === null;
    }

    public function getInitError(): ?string
    {
        return $this->initError;
    }

    public function isBreakerOpen(): bool
    {
        return $this->breaker?->isOpen() ?? false;
    }

    public function cannotShareBreaker(): bool
    {
        return $this->isEnabled() && $this->breaker?->cannotShare() === true;
    }

    /**
     * @return bool whether the breaker is closed afterwards
     */
    public function resetBreaker(): bool
    {
        return $this->breaker?->reset() ?? true;
    }

    /**
     * Called from ucowatchdog_hook_exception_handler().
     */
    public function handleException(Throwable $exception): void
    {
        if (!$this->isEnabled() || $this->inReporterCall) {
            $this->logCapture->markExceptionHandled();
            return;
        }

        // Outside the guard: loading the session makes SimpleSAML\Logger release the lines it held
        $trackId = $this->trackId();
        $this->flushLog();

        // After those lines, also when ignored: Error::show() logs the exception again
        $this->logCapture->markExceptionHandled();

        if (SamlErrorClassifier::shouldIgnore($exception, $this->config)) {
            return;
        }

        // Never disrupt SimpleSAMLphp's error page rendering
        $this->guarded(function () use ($exception, $trackId): void {
            $context = SamlErrorClassifier::extractContext($exception, $trackId, $_GET);
            $event = $this->exceptionEvent($exception);

            withScope(static function (Scope $scope) use ($exception, $context, $event): void {
                $scope->setTag('source', 'exception_handler');
                foreach ($context['tags'] as $key => $value) {
                    $scope->setTag($key, $value);
                }
                if ($context['extra'] !== []) {
                    $scope->setContext('saml', $context['extra']);
                }

                captureEvent($event, EventHint::fromArray(['exception' => $exception]));
            });
        });
    }

    /**
     * Called from WatchdogLoggingHandler::log() with the raw line and the current log format.
     */
    public function handleLog(int $level, string $line, string $format = ''): void
    {
        if (!$this->isEnabled() || $this->inReporterCall) {
            return;
        }

        $this->guarded(fn () => $this->logCapture->log($level, $line, $format));

        if ($this->logCapture->hasHeldEntry() && !$this->shutdownFlushRegistered) {
            $this->shutdownFlushRegistered = true;
            register_shutdown_function(function (): void {
                // Reset first: entries logged later during shutdown register a new flush
                $this->shutdownFlushRegistered = false;
                $this->flushLog();
            });
        }
    }

    /**
     * What the end of the request does: sends the held log entry and, once the
     * response is finished, what was captured during the request.
     */
    public function finishRequest(): void
    {
        $this->flushLog();

        // Not skipped when a fatal error left the guard set. The breaker's warning must not become an event
        $this->guarded(fn () => $this->transport?->drain(), evenIfSet: true);
    }

    private function flushLog(): void
    {
        $this->guarded($this->logCapture->flush(...));
    }

    /**
     * The only way into the SDK: what it logs or raises meanwhile must not come back as an event.
     *
     * @return ?Throwable what the call threw; null also when the call was skipped
     */
    private function guarded(Closure $call, bool $evenIfSet = false): ?Throwable
    {
        if ($this->inReporterCall && !$evenIfSet) {
            return null;
        }

        $this->inReporterCall = true;
        try {
            $call();
        } catch (Throwable $e) {
            return $e;
        } finally {
            $this->inReporterCall = false;
        }

        return null;
    }

    private function bindClient(
        CircuitBreaker $breaker,
        ?TransportInterface $transport,
        ?HttpClientInterface $httpClient,
        ?Closure $finishResponse,
    ): void {
        $config = $this->config;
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
                $breaker,
                static function (FailureOutcome $outcome) use ($config): void {
                    if ($outcome === FailureOutcome::AlreadyOpen) {
                        return;
                    }

                    try {
                        Logger::warning(match (true) {
                            $outcome === FailureOutcome::Opened => sprintf(
                                'ucowatchdog: collector unreachable, sending paused for %d s',
                                $config->breakerTtl,
                            ),
                            $config->breakerDir === null =>
                                'ucowatchdog: collector unreachable and the circuit breaker has no directory '
                                . '(neither breaker_dir nor cachedir is set); '
                                . 'sending is paused for this request only',
                            default => sprintf(
                                'ucowatchdog: collector unreachable and the circuit breaker marker '
                                . 'cannot be written in %s; sending is paused for this request only',
                                $config->breakerDir,
                            ),
                        });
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
                return Scrubber::scrubEvent($event);
            },
        ];

        if ($config->release !== null) {
            $options['release'] = $config->release;
        }

        $finishResponse ??= self::finishResponseFunction();
        if ($finishResponse !== null) {
            register_shutdown_function(function (): void {
                // Registered from within shutdown to run after the functions that can still capture
                register_shutdown_function($this->finishRequest(...));
            });
        }

        // What Sentry\init() does, with the SDK's own transport behind the queue
        $builder = ClientBuilder::create($options);
        $this->transport = new DeferredTransport(
            $transport ?? $builder->getTransport(),
            $finishResponse === null ? null : static function () use ($finishResponse): void {
                $finishResponse();
                if (session_status() === PHP_SESSION_ACTIVE) {
                    // The native session lock would hold the user's next request until the sends end
                    session_write_close();
                }
            },
        );
        SentrySdk::init()->bindClient($builder->setTransport($this->transport)->getClient());
    }

    /**
     * What Sentry\Client::addThrowableToEvent() builds, following the cause of SimpleSAMLphp errors too.
     */
    private function exceptionEvent(Throwable $exception): Event
    {
        $event = Event::createEvent();
        $builder = SentrySdk::getCurrentHub()->getClient()?->getStacktraceBuilder();
        if ($builder === null) {
            return $event;
        }

        if ($exception instanceof ErrorException) {
            $event->setLevel(Severity::fromError($exception->getSeverity()));
        }

        $exceptions = [];
        foreach (SamlErrorClassifier::chain($exception) as $current) {
            $bag = new ExceptionDataBag($current, null, new ExceptionMechanism(
                ExceptionMechanism::TYPE_GENERIC,
                true,
                ['code' => $current->getCode()],
            ));
            if ($current instanceof UnserializableException) {
                // Its PHP trace is where SimpleSAMLphp wrapped the cause, not where the cause was thrown
                $bag->setType($current->getClass());
                $event->setContext('cause', ['backtrace' => $current->getBacktrace()]);
            } else {
                $bag->setStacktrace($builder->buildFromException($current));
            }
            $exceptions[] = $bag;
        }
        $event->setExceptions($exceptions);

        return $event;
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

    private function trackId(): ?string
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
}
