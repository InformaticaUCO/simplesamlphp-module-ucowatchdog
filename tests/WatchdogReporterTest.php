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
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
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

    protected function setUp(): void
    {
        WatchdogReporter::resetForTests();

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
        WatchdogReporter::resetForTests();
        Logger::setLoggingHandler(null);
    }

    public function testErrorWithBacktraceBecomesASingleEvent(): void
    {
        $transport = $this->initReporter();

        WatchdogReporter::handleLog(
            Logger::ERR,
            '[abcdef1234] SimpleSAML\Error\Exception: Warning - oops at /a.php:3',
            '[%trackid] %msg',
        );
        WatchdogReporter::handleLog(Logger::ERR, 'Backtrace:');
        WatchdogReporter::handleLog(Logger::ERR, '1 /a.php:3 (foo)');
        WatchdogReporter::handleLog(Logger::ERR, '0 /index.php:9 (N/A)');
        $this->assertCount(0, $transport->events, 'Event must wait for its backtrace');

        WatchdogReporter::handleLog(Logger::INFO, 'Unrelated line');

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

        WatchdogReporter::handleLog(Logger::ERR, 'Earlier error');
        WatchdogReporter::handleException(new RuntimeException('Boom'));
        WatchdogReporter::handleLog(Logger::ERR, 'RuntimeException: Boom');
        WatchdogReporter::flushPendingLog();

        $this->assertCount(2, $transport->events);
        $this->assertSame('Earlier error', $transport->events[0]->getMessage());
        $this->assertSame('exception_handler', $transport->events[1]->getTags()['source']);
    }

    public function testIgnoredExceptionFlushesPendingLogAndSuppressesLaterLogs(): void
    {
        $transport = $this->initReporter();

        WatchdogReporter::handleLog(Logger::ERR, 'Earlier error');
        WatchdogReporter::handleException(new SspError('WRONGUSERPASS'));
        WatchdogReporter::handleLog(Logger::ERR, 'WRONGUSERPASS');
        WatchdogReporter::flushPendingLog();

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
        WatchdogReporter::handleLog(Logger::ERR, 'First');
        WatchdogReporter::handleLog(Logger::ERR, 'Second');
        WatchdogReporter::flushPendingLog();
        $hub->bindClient($client);
        WatchdogReporter::handleException(new RuntimeException('Boom'));

        $this->assertCount(1, $transport->events);
        $this->assertSame(['First', 'Second'], $this->messages($transport->events[0]->getBreadcrumbs()));
    }

    public function testLinesLoggedWhileSendingAreIgnored(): void
    {
        $transport = $this->initReporter();
        configureScope(static function (Scope $scope): void {
            $scope->addEventProcessor(static function (Event $event): Event {
                WatchdogReporter::handleLog(Logger::ERR, 'Logged while sending');
                WatchdogReporter::handleLog(Logger::INFO, 'Breadcrumb while sending');

                return $event;
            });
        });

        WatchdogReporter::handleLog(Logger::ERR, 'Boom');
        WatchdogReporter::handleException(new RuntimeException('Boom'));
        WatchdogReporter::flushPendingLog();

        $this->assertCount(2, $transport->events);
        $this->assertSame(['Boom'], $this->messages($transport->events[1]->getBreadcrumbs()));
    }

    public function testRequestBodyKeepsOnlyAllowListedValues(): void
    {
        $transport = $this->initReporter();
        $this->attachRequest([
            'url' => 'https://idp.example.org/sso?SAMLRequest=abc&RelayState=xyz',
            'query_string' => 'SAMLRequest=abc&RelayState=xyz',
            'data' => [
                'username' => 'jdoe',
                'password' => 'hunter2',
                'otp' => '123456',
                'AuthState' => '_123',
                'SAMLRequest' => 'fZJNb',
                'nested' => ['username' => 'jdoe'],
            ],
        ]);

        WatchdogReporter::handleLog(Logger::ERR, 'Boom');
        WatchdogReporter::flushPendingLog();

        $request = $transport->events[0]->getRequest();
        $this->assertSame([
            'username' => 'jdoe',
            'password' => '[Filtered]',
            'otp' => '[Filtered]',
            'AuthState' => '[Filtered]',
            'SAMLRequest' => 'fZJNb',
            'nested' => '[Filtered]',
        ], $request['data']);
        $this->assertSame('https://idp.example.org/sso?SAMLRequest=abc&RelayState=xyz', $request['url']);
        $this->assertSame('SAMLRequest=abc&RelayState=xyz', $request['query_string']);
    }

    public function testNonKeyValueRequestBodyIsReplaced(): void
    {
        $transport = $this->initReporter();
        $this->attachRequest(['data' => 'otp=123456']);

        WatchdogReporter::handleLog(Logger::ERR, 'Boom');
        WatchdogReporter::flushPendingLog();

        $this->assertSame('[Filtered]', $transport->events[0]->getRequest()['data']);
    }

    public function testMalformedDsnDisablesReportingAndKeepsTheReason(): void
    {
        WatchdogReporter::init(new WatchdogConfig(dsn: 'not-a-dsn'));

        $this->assertFalse(WatchdogReporter::isEnabled());
        $this->assertSame(
            'The "<dsn>" DSN must contain a scheme, a host, a user and a path component.',
            WatchdogReporter::getInitError(),
        );
    }

    public function testSuccessfulInitHasNoError(): void
    {
        $this->initReporter();

        $this->assertTrue(WatchdogReporter::isEnabled());
        $this->assertNull(WatchdogReporter::getInitError());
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

    /**
     * @return TransportInterface&object{events: Event[]}
     */
    private function initReporter(int $maxLogEvents = 5): TransportInterface
    {
        $transport = new class () implements TransportInterface {
            /** @var Event[] */
            public array $events = [];

            public function send(Event $event): Result
            {
                $this->events[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        WatchdogReporter::init(new WatchdogConfig(dsn: self::DSN, maxLogEventsPerRequest: $maxLogEvents), $transport);

        return $transport;
    }
}
