<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\Breadcrumb;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Scope;
use SimpleSAML\Configuration;
use SimpleSAML\Error\Error as SspError;
use SimpleSAML\Logger;
use SimpleSAML\Logger\LoggingHandlerInterface;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;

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
            throw new SspError(['PROCESSASSERTION', 'password' => $password, 'reason' => 'LDAP down']);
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
