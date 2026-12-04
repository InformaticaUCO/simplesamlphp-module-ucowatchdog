<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use PHPUnit\Framework\TestCase;
use Closure;
use RuntimeException;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use SimpleSAML\Configuration;
use SimpleSAML\Logger;
use SimpleSAML\Logger\LoggingHandlerInterface;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;

use function Sentry\captureMessage;

final class DeferredSendTest extends TestCase
{
    private const DSN = 'https://key@glitchtip.example.org/1';

    /** @var string[] */
    public static array $logged = [];

    /** @var string[] 'finish' and the sent messages, in the order they happened */
    private array $timeline = [];

    private string $dir;

    protected function setUp(): void
    {
        WatchdogReporter::resetForTests();

        $this->dir = sys_get_temp_dir() . '/ucowatchdog-test-' . bin2hex(random_bytes(6));
        mkdir($this->dir);

        self::$logged = [];
        Logger::setLogLevel(Logger::INFO);
        Logger::setLoggingHandler(new class () implements LoggingHandlerInterface {
            public function __construct(?Configuration $config = null)
            {
            }

            public function log(int $level, string $string): void
            {
                DeferredSendTest::$logged[] = $string;
                WatchdogReporter::handleLog($level, $string);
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
        array_map(unlink(...), glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    public function testNothingIsSentBeforeTheResponseIsFinished(): void
    {
        $this->initReporter();

        WatchdogReporter::handleLog(Logger::ERR, 'Logged error');
        WatchdogReporter::handleLog(Logger::INFO, 'Next line');
        WatchdogReporter::handleException(new RuntimeException('Boom'));
        $this->assertSame([], $this->timeline());

        WatchdogReporter::drain();

        $this->assertSame(['finish', 'Logged error', 'RuntimeException'], $this->timeline());
    }

    public function testDrainSendsTheErrorLoggedLast(): void
    {
        $this->initReporter();

        WatchdogReporter::handleLog(Logger::ERR, 'Last line of the request');
        WatchdogReporter::drain();

        $this->assertSame(['finish', 'Last line of the request'], $this->timeline());
    }

    public function testEventKeepsTheScopeItHadWhenCaptured(): void
    {
        $transport = $this->initReporter();

        WatchdogReporter::handleLog(Logger::NOTICE, 'Before the error');
        WatchdogReporter::handleLog(Logger::ERR, '[abcdef1234] Logged error', '[%trackid] %msg');
        WatchdogReporter::handleLog(Logger::ERR, 'Backtrace:');
        WatchdogReporter::handleLog(Logger::ERR, '0 /index.php:9 (N/A)');
        WatchdogReporter::handleLog(Logger::NOTICE, 'After the error');
        WatchdogReporter::handleException(new RuntimeException('Boom'));
        WatchdogReporter::drain();

        [$logged, $exception] = $transport->events;
        $this->assertSame(['source' => 'logger', 'track_id' => 'abcdef1234'], $logged->getTags());
        $this->assertSame(['Backtrace:', '0 /index.php:9 (N/A)'], $logged->getContexts()['log']['backtrace']);
        $this->assertSame(['Before the error'], $this->breadcrumbs($logged));
        $this->assertSame('exception_handler', $exception->getTags()['source']);
        $this->assertSame(['Before the error', 'Logged error', 'After the error'], $this->breadcrumbs($exception));
    }

    public function testCapOnLogEventsStillApplies(): void
    {
        $transport = $this->initReporter(maxLogEvents: 2);

        foreach (['One', 'Two', 'Three', 'Four'] as $message) {
            WatchdogReporter::handleLog(Logger::ERR, $message);
        }
        WatchdogReporter::drain();

        $this->assertSame(['finish', 'One', 'Two'], $this->timeline());
        $this->assertCount(2, $transport->events);
    }

    public function testResponseIsLeftAloneWhenThereIsNothingToSend(): void
    {
        $this->initReporter();

        WatchdogReporter::handleLog(Logger::INFO, 'Only a breadcrumb');
        WatchdogReporter::drain();

        $this->assertSame([], $this->timeline());
    }

    public function testEventCapturedAfterTheDrainIsSentAtOnce(): void
    {
        $this->initReporter();

        WatchdogReporter::handleLog(Logger::ERR, 'During the request');
        WatchdogReporter::drain();
        WatchdogReporter::handleLog(Logger::ERR, 'Logged by a later shutdown function');
        WatchdogReporter::flushPendingLog();
        captureMessage('Captured by the SDK');

        $this->assertSame(
            ['finish', 'During the request', 'Logged by a later shutdown function', 'Captured by the SDK'],
            $this->timeline(),
        );
    }

    public function testFirstEventAfterAnEmptyDrainStillFinishesTheResponseFirst(): void
    {
        $this->initReporter();

        WatchdogReporter::drain();
        captureMessage('Fatal error seen late');

        $this->assertSame(['finish', 'Fatal error seen late'], $this->timeline());
    }

    public function testSendsOnCaptureWhenTheResponseCannotBeFinished(): void
    {
        $transport = $this->initReporter(canFinish: false);

        WatchdogReporter::handleLog(Logger::ERR, 'Logged error');
        WatchdogReporter::handleLog(Logger::INFO, 'Next line');
        $this->assertSame(['Logged error'], $this->timeline());

        WatchdogReporter::handleException(new RuntimeException('Boom'));
        $this->assertSame(['Logged error', 'RuntimeException'], $this->timeline());

        WatchdogReporter::drain();
        $this->assertCount(2, $transport->events);
    }

    public function testOpenBreakerStopsTheDrainFromTryingEachEvent(): void
    {
        $http = (new FakeHttpClient())->unreachable();
        $this->initReporter(http: $http);

        foreach (['One', 'Two', 'Three'] as $message) {
            WatchdogReporter::handleLog(Logger::ERR, $message);
        }
        $this->assertSame(0, $http->attempts);

        WatchdogReporter::drain();

        $this->assertSame(1, $http->attempts);
        $this->assertTrue(WatchdogReporter::isBreakerOpen());
    }

    public function testBreakerWarningIsLoggedWhileDrainingWithoutBecomingAnEvent(): void
    {
        $this->initReporter(http: (new FakeHttpClient())->unreachable(), logCaptureLevel: Logger::WARNING);

        WatchdogReporter::handleLog(Logger::ERR, 'One');
        WatchdogReporter::drain();
        $lastEvent = SentrySdk::getCurrentHub()->getLastEventId();
        WatchdogReporter::flushPendingLog();

        $this->assertCount(1, preg_grep('/collector unreachable, sending paused for 60 s$/', self::$logged) ?: []);
        $this->assertNotNull($lastEvent);
        $this->assertSame($lastEvent, SentrySdk::getCurrentHub()->getLastEventId());
    }

    public function testFailuresWhileDrainingNeverSurface(): void
    {
        $this->initReporter(failing: true, finish: static function (): void {
            throw new RuntimeException('cannot finish the response');
        });

        WatchdogReporter::handleLog(Logger::ERR, 'One');
        WatchdogReporter::handleLog(Logger::ERR, 'Two');
        WatchdogReporter::drain();

        $this->assertSame(['One', 'Two'], $this->timeline());
    }

    /**
     * @return string[]
     */
    private function breadcrumbs(Event $event): array
    {
        return array_map(static fn ($breadcrumb) => (string) $breadcrumb->getMessage(), $event->getBreadcrumbs());
    }

    /**
     * @return string[]
     */
    private function timeline(): array
    {
        return $this->timeline;
    }

    /**
     * @return TransportInterface&object{events: Event[]}
     */
    private function initReporter(
        int $maxLogEvents = 5,
        bool $canFinish = true,
        ?FakeHttpClient $http = null,
        ?Closure $finish = null,
        int $logCaptureLevel = Logger::ERR,
        bool $failing = false,
    ): TransportInterface {
        $record = function (string $entry): void {
            $this->timeline[] = $entry;
        };
        $transport = new class ($record, $failing) implements TransportInterface {
            /** @var Event[] */
            public array $events = [];

            public function __construct(private readonly Closure $record, private readonly bool $failing)
            {
            }

            public function send(Event $event): Result
            {
                $this->events[] = $event;
                ($this->record)($event->getMessage() ?? $event->getExceptions()[0]->getType());
                if ($this->failing) {
                    throw new RuntimeException('transport failure');
                }

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        WatchdogReporter::init(
            new WatchdogConfig(
                dsn: self::DSN,
                logCaptureLevel: $logCaptureLevel,
                maxLogEventsPerRequest: $maxLogEvents,
                breakerDir: $this->dir,
            ),
            $http === null ? $transport : null,
            $http,
            $canFinish ? ($finish ?? static fn () => $record('finish')) : null,
        );

        return $transport;
    }
}
