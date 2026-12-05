<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Closure;
use RuntimeException;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Scope;
use SimpleSAML\Configuration;
use SimpleSAML\Logger;
use SimpleSAML\Logger\LoggingHandlerInterface;
use SimpleSAML\Module\ucowatchdog\Watchdog;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;
use SimpleSAML\Session;

use function Sentry\captureMessage;
use function Sentry\configureScope;

final class DeferredSendTest extends TestCase
{
    private const DSN = 'https://key@glitchtip.example.org/1';

    /** @var string[] */
    public static array $logged = [];

    /** @var string[] 'finish' and the sent messages, in the order they happened */
    private array $timeline = [];

    private WatchdogReporter $reporter;

    protected function setUp(): void
    {
        // Without them, loading the session logs an error that would be captured
        Configuration::setPreLoadedConfig(Configuration::loadFromArray([], '[ARRAY]', 'simplesaml'), 'config.php');
        $_SERVER['REQUEST_URI'] = '/';

        self::$logged = [];
        Logger::setLogLevel(Logger::INFO);
        Logger::setLoggingHandler(new class () implements LoggingHandlerInterface {
            public function __construct(?Configuration $config = null)
            {
            }

            public function log(int $level, string $string): void
            {
                DeferredSendTest::$logged[] = $string;
                Watchdog::reporter()->handleLog($level, $string);
            }

            public function setLogFormat(string $format): void
            {
            }
        });
    }

    protected function tearDown(): void
    {
        Watchdog::reset();
        // Shutdown functions of the reporters built here must find no client
        SentrySdk::init();
        Logger::setLoggingHandler(null);
        Session::clearInternalState();
        unset($_SERVER['REQUEST_URI']);
        Configuration::clearInternalState();
    }

    public function testNothingIsSentBeforeTheResponseIsFinished(): void
    {
        $this->initReporter();

        $this->reporter->handleLog(Logger::ERR, 'Logged error');
        $this->reporter->handleLog(Logger::INFO, 'Next line');
        $this->reporter->handleException(new RuntimeException('Boom'));
        $this->assertSame([], $this->timeline());

        $this->reporter->finishRequest();

        $this->assertSame(['finish', 'Logged error', 'RuntimeException'], $this->timeline());
    }

    public function testDrainSendsTheErrorLoggedLast(): void
    {
        $this->initReporter();

        $this->reporter->handleLog(Logger::ERR, 'Last line of the request');
        $this->reporter->finishRequest();

        $this->assertSame(['finish', 'Last line of the request'], $this->timeline());
    }

    public function testEventKeepsTheScopeItHadWhenCaptured(): void
    {
        $transport = $this->initReporter();

        $this->reporter->handleLog(Logger::NOTICE, 'Before the error');
        $this->reporter->handleLog(Logger::ERR, '[abcdef1234] Logged error', '[%trackid] %msg');
        $this->reporter->handleLog(Logger::ERR, 'Backtrace:');
        $this->reporter->handleLog(Logger::ERR, '0 /index.php:9 (N/A)');
        $this->reporter->handleLog(Logger::NOTICE, 'After the error');
        $this->reporter->handleException(new RuntimeException('Boom'));
        $this->reporter->finishRequest();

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
            $this->reporter->handleLog(Logger::ERR, $message);
        }
        $this->reporter->finishRequest();

        $this->assertSame(['finish', 'One', 'Two'], $this->timeline());
        $this->assertCount(2, $transport->events);
    }

    public function testResponseIsLeftAloneWhenThereIsNothingToSend(): void
    {
        $this->initReporter();

        $this->reporter->handleLog(Logger::INFO, 'Only a breadcrumb');
        $this->reporter->finishRequest();

        $this->assertSame([], $this->timeline());
    }

    public function testEventCapturedAfterTheDrainIsSentAtOnce(): void
    {
        $this->initReporter();

        $this->reporter->handleLog(Logger::ERR, 'During the request');
        $this->reporter->finishRequest();
        $this->reporter->handleLog(Logger::ERR, 'Logged by a later shutdown function');
        $this->reporter->finishRequest();
        captureMessage('Captured by the SDK');

        $this->assertSame(
            ['finish', 'During the request', 'Logged by a later shutdown function', 'Captured by the SDK'],
            $this->timeline(),
        );
    }

    public function testFirstEventAfterAnEmptyDrainStillFinishesTheResponseFirst(): void
    {
        $this->initReporter();

        $this->reporter->finishRequest();
        captureMessage('Fatal error seen late');

        $this->assertSame(['finish', 'Fatal error seen late'], $this->timeline());
    }

    public function testSendsOnCaptureWhenTheResponseCannotBeFinished(): void
    {
        $transport = $this->initReporter(canFinish: false);

        $this->reporter->handleLog(Logger::ERR, 'Logged error');
        $this->reporter->handleLog(Logger::INFO, 'Next line');
        $this->assertSame(['Logged error'], $this->timeline());

        $this->reporter->handleException(new RuntimeException('Boom'));
        $this->assertSame(['Logged error', 'RuntimeException'], $this->timeline());

        $this->reporter->finishRequest();
        $this->assertCount(2, $transport->events);
    }

    public function testUnreachableCollectorCostsOneAttemptWhileDraining(): void
    {
        $http = (new FakeHttpClient())->unreachable();
        $this->initReporter(http: $http);

        foreach (['One', 'Two', 'Three'] as $message) {
            $this->reporter->handleLog(Logger::ERR, $message);
        }
        $this->assertSame(0, $http->attempts);

        $this->reporter->finishRequest();

        $this->assertSame(1, $http->attempts);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testWarningIsLoggedOnceWhileDrainingWithoutBecomingAnEvent(bool $canFinish): void
    {
        $http = (new FakeHttpClient())->unreachable();
        $this->initReporter(
            canFinish: $canFinish,
            http: $http,
            logCaptureLevel: Logger::WARNING,
        );
        $captured = [];
        configureScope(static function (Scope $scope) use (&$captured): void {
            $scope->addEventProcessor(static function (Event $event) use (&$captured): Event {
                $captured[] = $event->getMessage();

                return $event;
            });
        });

        foreach (['One', 'Two', 'Three'] as $message) {
            $this->reporter->handleLog(Logger::ERR, $message);
        }
        $this->reporter->finishRequest();
        $this->reporter->finishRequest();

        $this->assertSame(1, $http->attempts);
        $this->assertCount(1, preg_grep('/collector unreachable, nothing else is sent in this request$/', self::$logged) ?: []);
        $this->assertSame(['One', 'Two', 'Three'], $captured);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testWarningOfAnSdkCaptureOutsideTheReporterDoesNotBecomeAnEvent(bool $canFinish): void
    {
        $http = (new FakeHttpClient())->unreachable();
        $this->initReporter(canFinish: $canFinish, http: $http, logCaptureLevel: Logger::WARNING);
        $captured = [];
        configureScope(static function (Scope $scope) use (&$captured): void {
            $scope->addEventProcessor(static function (Event $event) use (&$captured): Event {
                $captured[] = $event->getMessage();

                return $event;
            });
        });

        captureMessage('Fatal error captured by the SDK integration');
        $this->reporter->finishRequest();
        $this->reporter->finishRequest();

        $this->assertSame(1, $http->attempts);
        $this->assertCount(1, preg_grep('/collector unreachable, nothing else is sent in this request$/', self::$logged) ?: []);
        $this->assertSame(['Fatal error captured by the SDK integration'], $captured);
    }

    public function testFailuresWhileDrainingNeverSurface(): void
    {
        $this->initReporter(failing: true, finish: static function (): void {
            throw new RuntimeException('cannot finish the response');
        });

        $this->reporter->handleLog(Logger::ERR, 'One');
        $this->reporter->handleLog(Logger::ERR, 'Two');
        $this->reporter->finishRequest();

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

    private function initReporter(
        int $maxLogEvents = 5,
        bool $canFinish = true,
        ?FakeHttpClient $http = null,
        ?Closure $finish = null,
        int $logCaptureLevel = Logger::ERR,
        bool $failing = false,
    ): RecordingTransport {
        $record = function (string $entry): void {
            $this->timeline[] = $entry;
        };
        $transport = new RecordingTransport(static function (Event $event) use ($record, $failing): void {
            $record($event->getMessage() ?? $event->getExceptions()[0]->getType());
            if ($failing) {
                throw new RuntimeException('transport failure');
            }
        });

        $this->reporter = new WatchdogReporter(
            new WatchdogConfig(
                dsn: self::DSN,
                logCaptureLevel: $logCaptureLevel,
                maxLogEventsPerRequest: $maxLogEvents,
            ),
            $http === null ? $transport : null,
            $http,
            $canFinish ? ($finish ?? static fn () => $record('finish')) : null,
        );
        Watchdog::install($this->reporter);

        return $transport;
    }
}
