<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use ErrorException;
use Exception;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Sentry\Breadcrumb;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\SentrySdk;
use Sentry\Severity;
use Sentry\State\Scope;
use SimpleSAML\Configuration;
use SimpleSAML\Error\Error as SspError;
use SimpleSAML\Error\Exception as SspException;
use SimpleSAML\Logger;
use SimpleSAML\Logger\LoggingHandlerInterface;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;
use Throwable;

use function Sentry\captureException;
use function Sentry\configureScope;

final class WatchdogReporterTest extends TestCase
{
    private const DSN = 'https://key@glitchtip.example.org/1';

    private WatchdogReporter $reporter;

    protected function setUp(): void
    {
        // The track ID lookup logs a session error when there is no SimpleSAMLphp config
        Logger::setLoggingHandler(new class () implements LoggingHandlerInterface {
            public function __construct(?Configuration $config = null)
            {
            }

            public function log(int $level, string $string): void
            {
            }

            public function setLogFormat(string $format): void
            {
            }
        });
    }

    protected function tearDown(): void
    {
        // Shutdown functions of the reporters built here must find no client
        SentrySdk::init();
        Logger::setLoggingHandler(null);
    }

    public function testErrorWithBacktraceBecomesASingleEvent(): void
    {
        $transport = $this->initReporter();

        $this->reporter->handleLog(
            Logger::ERR,
            '[abcdef1234] SimpleSAML\Error\Exception: Warning - oops at /a.php:3',
            '[%trackid] %msg',
        );
        $this->reporter->handleLog(Logger::ERR, 'Backtrace:');
        $this->reporter->handleLog(Logger::ERR, '1 /a.php:3 (foo)');
        $this->reporter->handleLog(Logger::ERR, '0 /index.php:9 (N/A)');
        $this->assertCount(0, $transport->events, 'Event must wait for its backtrace');

        $this->reporter->handleLog(Logger::INFO, 'Unrelated line');

        $this->assertCount(1, $transport->events);
        $event = $transport->events[0];
        $this->assertSame('SimpleSAML\Error\Exception: Warning - oops at /a.php:3', $event->getMessage());
        $this->assertSame('abcdef1234', $event->getTags()['track_id']);
        $this->assertSame(
            ['Backtrace:', '1 /a.php:3 (foo)', '0 /index.php:9 (N/A)'],
            $event->getContexts()['log']['backtrace'],
        );
    }

    public function testExceptionFlushesPendingLogAndSuppressesLaterLogs(): void
    {
        $transport = $this->initReporter();

        $this->reporter->handleLog(Logger::ERR, 'Earlier error');
        $this->reporter->handleException(new RuntimeException('Boom'));
        $this->reporter->handleLog(Logger::ERR, 'RuntimeException: Boom');
        $this->reporter->finishRequest();

        $this->assertCount(2, $transport->events);
        $this->assertSame('Earlier error', $transport->events[0]->getMessage());
        $this->assertSame('exception_handler', $transport->events[1]->getTags()['source']);
    }

    public function testIgnoredExceptionFlushesPendingLogAndSuppressesLaterLogs(): void
    {
        $transport = $this->initReporter();

        $this->reporter->handleLog(Logger::ERR, 'Earlier error');
        $this->reporter->handleException(new SspError('WRONGUSERPASS'));
        $this->reporter->handleLog(Logger::ERR, 'WRONGUSERPASS');
        $this->reporter->finishRequest();

        $this->assertSame(['Earlier error'], $this->messages($transport->events));
    }

    public function testCauseOfASimpleSamlphpErrorIsInTheEvent(): void
    {
        $transport = $this->initReporter();

        $this->reporter->handleException(
            new SspError('PROCESSASSERTION', new RuntimeException('Signature validation failed', 7)),
        );

        $this->assertCount(1, $transport->events);
        [$error, $cause] = $transport->events[0]->getExceptions();
        $this->assertSame([SspError::class, 'PROCESSASSERTION'], [$error->getType(), $error->getValue()]);
        $this->assertNotNull($error->getStacktrace());
        $this->assertSame(
            [RuntimeException::class, 'Signature validation failed'],
            [$cause->getType(), $cause->getValue()],
        );
        $this->assertSame(['code' => 7], $cause->getMechanism()?->getData());
        $this->assertNull($cause->getStacktrace(), 'The trace of the wrapper is not where the cause was thrown');
        $this->assertStringStartsWith(
            __FILE__ . ':',
            $transport->events[0]->getContexts()['cause']['backtrace'][0],
        );
    }

    public function testOrdinaryExceptionIsSentAsTheSdkSendsIt(): void
    {
        $transport = $this->initReporter();
        $exception = new LogicException('Outer', 3, new ErrorException('Inner', 5, E_WARNING));
        $warning = new ErrorException('Warning', 0, E_WARNING);

        captureException($exception);
        captureException($warning);
        $this->reporter->handleException($exception);
        $this->reporter->handleException($warning);

        [$sdk, $sdkWarning, $own, $ownWarning] = $transport->events;
        $this->assertCount(2, $own->getExceptions());
        $this->assertEquals($sdk->getExceptions(), $own->getExceptions());
        $this->assertEquals($sdk->getLevel(), $own->getLevel());
        $this->assertEquals($sdkWarning->getExceptions(), $ownWarning->getExceptions());
        $this->assertEquals(Severity::warning(), $ownWarning->getLevel());
    }

    public function testEveryExceptionOfALongChainIsSent(): void
    {
        $transport = $this->initReporter();
        $exception = new SspError('PROCESSASSERTION', new SspException('Cause 0'));
        for ($i = 1; $i <= 20; $i++) {
            $exception = new RuntimeException('Previous ' . $i, 0, $exception);
        }

        $this->reporter->handleException($exception);

        $exceptions = $transport->events[0]->getExceptions();
        $this->assertCount(22, $exceptions);
        $this->assertSame('Cause 0', $exceptions[21]->getValue());
    }

    public function testCyclicChainsEnd(): void
    {
        $transport = $this->initReporter();
        $previous = new RuntimeException('Inner');
        $cyclic = new RuntimeException('Outer', 0, $previous);
        (new ReflectionProperty(Exception::class, 'previous'))->setValue($previous, $cyclic);
        $ownCause = new class ('Its own cause') extends SspException {
            public function getCause(): Throwable
            {
                return $this;
            }
        };

        $this->reporter->handleException($cyclic);
        $this->reporter->handleException($ownCause);

        $this->assertSame(['Outer', 'Inner'], $this->values($transport->events[0]));
        $this->assertSame(['Its own cause'], $this->values($transport->events[1]));
    }

    public function testOnlyTheOuterExceptionDecidesWhatIsIgnored(): void
    {
        $transport = $this->initReporter();

        $this->reporter->handleException(new SspError('PROCESSASSERTION', new SspError('WRONGUSERPASS')));
        $this->reporter->handleException(new SspError('WRONGUSERPASS', new RuntimeException('Boom')));

        $this->assertCount(1, $transport->events);
        $this->assertSame(['PROCESSASSERTION', 'WRONGUSERPASS'], $this->values($transport->events[0]));
    }

    public function testLogEventThatFailsStillCountsAndLeavesItsBreadcrumb(): void
    {
        $transport = $this->initReporter(maxLogEvents: 1);
        $hub = SentrySdk::getCurrentHub();
        $client = $hub->getClient();
        $this->assertNotNull($client);
        $failing = $this->createMock(ClientInterface::class);
        $failing->method('getOptions')->willReturn($client->getOptions());
        $failing->expects($this->once())->method('captureMessage')->willThrowException(new RuntimeException('SDK'));

        $hub->bindClient($failing);
        $this->reporter->handleLog(Logger::ERR, 'First');
        $this->reporter->handleLog(Logger::ERR, 'Second');
        $this->reporter->finishRequest();
        $hub->bindClient($client);
        $this->reporter->handleException(new RuntimeException('Boom'));

        $this->assertCount(1, $transport->events);
        $this->assertSame(['First', 'Second'], $this->messages($transport->events[0]->getBreadcrumbs()));
    }

    public function testLinesLoggedWhileSendingAreIgnored(): void
    {
        $transport = $this->initReporter();
        $reporter = $this->reporter;
        configureScope(static function (Scope $scope) use ($reporter): void {
            $scope->addEventProcessor(static function (Event $event) use ($reporter): Event {
                $reporter->handleLog(Logger::ERR, 'Logged while sending');
                $reporter->handleLog(Logger::INFO, 'Breadcrumb while sending');

                return $event;
            });
        });

        $this->reporter->handleLog(Logger::ERR, 'Boom');
        $this->reporter->handleException(new RuntimeException('Boom'));
        $this->reporter->finishRequest();

        $this->assertCount(2, $transport->events);
        $this->assertSame(['Boom'], $this->messages($transport->events[1]->getBreadcrumbs()));
    }

    public function testErrorLoggedWhileSendingDoesNotBecomeAnEvent(): void
    {
        $transport = $this->initReporter();
        $reporter = $this->reporter;
        configureScope(static function (Scope $scope) use ($reporter): void {
            $scope->addEventProcessor(static function (Event $event) use ($reporter): Event {
                $reporter->handleLog(Logger::ERR, 'Logged while sending');
                $reporter->handleLog(Logger::INFO, 'Next line');

                return $event;
            });
        });

        $reporter->handleLog(Logger::ERR, 'Boom');
        $reporter->finishRequest();
        $reporter->finishRequest();

        $this->assertSame(['Boom'], $this->messages($transport->events));
    }

    public function testCapturedEventArrivesScrubbed(): void
    {
        $transport = $this->initReporter();
        $this->attachRequest([
            'headers' => ['Host' => ['idp.example.org'], 'Authorization' => ['Bearer xyz']],
            'data' => ['username' => 'jdoe', 'password' => 'hunter2'],
            'cookies' => ['SimpleSAMLSessionID' => '123'],
        ]);

        $this->reporter->handleLog(Logger::ERR, 'Boom');
        $this->reporter->finishRequest();

        $this->assertCount(1, $transport->events);
        $this->assertSame([
            'headers' => ['Host' => ['idp.example.org'], 'Authorization' => '[Filtered]'],
            'data' => ['username' => 'jdoe', 'password' => '[Filtered]'],
            'cookies' => [],
        ], $transport->events[0]->getRequest());
    }

    public function testCredentialsInTheExceptionAreNotSent(): void
    {
        $ignoreArgs = (string) ini_set('zend.exception_ignore_args', '0');
        // Not a literal: the lines of this file are sent as context of the frames
        $secret = bin2hex(random_bytes(6));
        $login = static function (string $username, string $password): never {
            $bind = static function (string $password): never {
                throw new RuntimeException('Bind failed');
            };
            try {
                $bind($password);
            } catch (RuntimeException $e) {
                $cause = new SspError(['UNHANDLEDEXCEPTION', 'token' => $password], $e);
            }
            throw new SspError(['PROCESSASSERTION', 'password' => $password, 'reason' => 'LDAP down'], $cause);
        };

        try {
            $login('jdoe', $secret);
        } catch (SspError $error) {
        } finally {
            ini_set('zend.exception_ignore_args', $ignoreArgs);
        }
        $this->assertContains($secret, $error->getTrace()[0]['args'] ?? []);

        $httpClient = new FakeHttpClient();
        $this->reporter = new WatchdogReporter(new WatchdogConfig(dsn: self::DSN), httpClient: $httpClient);
        $this->reporter->handleException($error);
        $this->reporter->finishRequest();

        $this->assertCount(1, $httpClient->bodies);
        $this->assertStringContainsString('LDAP down', $httpClient->bodies[0]);
        $this->assertStringContainsString('Bind failed', $httpClient->bodies[0]);
        $this->assertStringContainsString('\"token\":\"[Filtered]\"', $httpClient->bodies[0]);
        $this->assertStringContainsString('"saml_parameters":{"password":"[Filtered]"', $httpClient->bodies[0]);
        $this->assertStringNotContainsString($secret, $httpClient->bodies[0]);
    }

    public function testMalformedDsnDisablesReportingAndKeepsTheReason(): void
    {
        $this->reporter = new WatchdogReporter(new WatchdogConfig(dsn: 'not-a-dsn', environment: 'staging'));

        $this->assertFalse($this->reporter->isEnabled());
        $this->assertSame('staging', $this->reporter->getConfig()->environment);
        $this->assertSame(
            'The "<dsn>" DSN must contain a scheme, a host, a user and a path component.',
            $this->reporter->getInitError(),
        );
    }

    public function testSuccessfulInitHasNoError(): void
    {
        $this->initReporter();

        $this->assertTrue($this->reporter->isEnabled());
        $this->assertNull($this->reporter->getInitError());
    }

    /**
     * @param array<Event|Breadcrumb> $items
     *
     * @return array<int, ?string>
     */
    private function messages(array $items): array
    {
        return array_map(static fn (Event|Breadcrumb $item): ?string => $item->getMessage(), $items);
    }

    /**
     * @return string[]
     */
    private function values(Event $event): array
    {
        return array_map(
            static fn (ExceptionDataBag $exception): string => $exception->getValue(),
            $event->getExceptions(),
        );
    }

    /**
     * The SDK attaches no request under CLI, so tests inject one.
     *
     * @param array<string, mixed> $request
     */
    private function attachRequest(array $request): void
    {
        configureScope(static function (Scope $scope) use ($request): void {
            $scope->addEventProcessor(static function (Event $event) use ($request): Event {
                $event->setRequest($request);

                return $event;
            });
        });
    }

    private function initReporter(int $maxLogEvents = 5): RecordingTransport
    {
        $transport = new RecordingTransport();
        $this->reporter = new WatchdogReporter(
            new WatchdogConfig(dsn: self::DSN, maxLogEventsPerRequest: $maxLogEvents),
            $transport,
        );

        return $transport;
    }
}
