<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\Event;
use Sentry\HttpClient\Request;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\State\Scope;
use SimpleSAML\Configuration;
use SimpleSAML\Logger;
use SimpleSAML\Logger\LoggingHandlerInterface;
use SimpleSAML\Module\ucowatchdog\Transport\BreakerHttpClient;
use SimpleSAML\Module\ucowatchdog\Transport\CircuitBreaker;
use SimpleSAML\Module\ucowatchdog\Transport\FailureOutcome;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;

use function Sentry\captureMessage;
use function Sentry\configureScope;

final class CircuitBreakerTest extends TestCase
{
    private const DSN = 'https://key@glitchtip.example.org/1';

    private string $dir;

    private ?string $breakerDir;

    /** @var string[] */
    public static array $logged = [];

    private WatchdogReporter $reporter;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ucowatchdog-test-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->breakerDir = $this->dir;

        self::$logged = [];
        Logger::setLogLevel(Logger::INFO);
        Logger::setLoggingHandler(new class () implements LoggingHandlerInterface {
            public function __construct(?Configuration $config = null)
            {
            }

            public function log(int $level, string $string): void
            {
                CircuitBreakerTest::$logged[] = $string;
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
        chmod($this->dir, 0755);
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    public function testFailureStopsSendingInLaterRequests(): void
    {
        $client = (new FakeHttpClient())->unreachable();

        $this->newRequest($client);
        $this->logError();
        $this->newRequest($client);
        $this->logError();

        $this->assertSame(1, $client->attempts);
    }

    public function testRetriesOnceTheMarkerExpires(): void
    {
        $client = (new FakeHttpClient())->unreachable();
        $this->newRequest($client);
        $this->logError();
        touch($this->marker(), time() - 61);

        $this->newRequest($client);
        $this->logError();

        $this->assertSame(2, $client->attempts);
    }

    public function testMarkerFromTheFutureDoesNotMuteReporting(): void
    {
        $client = (new FakeHttpClient())->unreachable();
        $this->newRequest($client);
        $this->logError();
        touch($this->marker(), time() + 3600);

        $this->newRequest($client);
        $this->logError();

        $this->assertSame(2, $client->attempts);
    }

    public function testOnlyOneRequestProbesAtExpiry(): void
    {
        $client = (new FakeHttpClient())->unreachable();
        $this->newRequest($client);
        $this->logError();
        touch($this->marker(), time() - 61);

        $concurrent = new FakeHttpClient();
        $other = new BreakerHttpClient($concurrent, new CircuitBreaker($this->dir, 60, self::DSN));
        $client->during = static function () use ($other): void {
            $other->sendRequest(new Request(), new Options(['dsn' => self::DSN]));
        };
        $this->newRequest($client);
        $this->logError();

        $this->assertSame(2, $client->attempts);
        $this->assertSame(0, $concurrent->attempts);
    }

    public function testSuccessfulProbeClosesTheBreaker(): void
    {
        $client = (new FakeHttpClient())->unreachable();
        $this->newRequest($client);
        $this->logError();
        touch($this->marker(), time() - 61);

        $client->status = 200;
        $client->error = '';
        $this->newRequest($client);
        $this->logError();
        $this->newRequest($client);
        $this->logError();

        $this->assertSame(3, $client->attempts);
    }

    public function testServerErrorWithEmptyBodyTripsTheBreaker(): void
    {
        $client = new FakeHttpClient();
        $client->status = 503;

        $this->newRequest($client);
        $this->logError();
        $this->newRequest($client);
        $this->logError();

        $this->assertSame(1, $client->attempts);
    }

    public function testClientExceptionTripsTheBreaker(): void
    {
        $client = new FakeHttpClient();
        $client->throw = new RuntimeException('The cURL PHP extension must be enabled');

        $this->newRequest($client);
        $this->logError();
        $this->newRequest($client);
        $this->logError();

        $this->assertSame(1, $client->attempts);
    }

    public function testEventDroppedByTheSdkDoesNotStopSending(): void
    {
        $client = new FakeHttpClient();
        $this->newRequest($client);
        configureScope(static function (Scope $scope): void {
            $scope->addEventProcessor(
                static fn (Event $event): ?Event => $event->getMessage() === 'Dropped' ? null : $event,
            );
        });

        $this->logError('Dropped');
        $this->logError('Kept');
        $this->newRequest($client);
        $this->logError('Next request');

        $this->assertSame(2, $client->attempts);
    }

    public function testUnwritableMarkerDirectoryCostsOneAttemptPerRequest(): void
    {
        $client = (new FakeHttpClient())->unreachable();
        $this->breakerDir = $this->dir . '/missing';

        $this->newRequest($client);
        $this->logError('One');
        $this->logError('Two');
        $this->reporter->handleException(new RuntimeException('Boom'));
        $this->assertSame(1, $client->attempts);

        $this->newRequest($client);
        $this->logError();
        $this->assertSame(2, $client->attempts);
    }

    public function testNoMarkerIsWrittenWithoutATtl(): void
    {
        $client = (new FakeHttpClient())->unreachable();

        $this->newRequest($client, ttl: 0);
        $this->logError();

        $this->assertSame(1, $client->attempts);
        $this->assertSame([], glob($this->dir . '/*'));
    }

    public function testSdkCaptureOutsideTheReporterIsGatedToo(): void
    {
        $client = (new FakeHttpClient())->unreachable();
        $this->newRequest($client);
        $this->logError();

        $this->newRequest($client);
        captureMessage('Fatal error captured by the SDK integration');

        $this->assertSame(1, $client->attempts);
    }

    public function testLogsOnceWhenTheBreakerTrips(): void
    {
        $client = (new FakeHttpClient())->unreachable();
        $this->newRequest($client);
        $this->logError();
        touch($this->marker(), time() - 61);
        $this->newRequest($client);
        $this->logError();

        $this->assertSame(['ucowatchdog: collector unreachable, sending paused for 60 s'], $this->warnings());
    }

    /**
     * @return array<string, array{?string, string}>
     */
    public static function unusableDirectories(): array
    {
        return [
            'missing' => ['/missing', 'the circuit breaker marker cannot be written in %s'],
            'a regular file' => ['/file', 'the circuit breaker marker cannot be written in %s'],
            'below a regular file' => ['/file/dir', 'the circuit breaker marker cannot be written in %s'],
            'none' => [null, 'the circuit breaker has no directory (neither breaker_dir nor cachedir is set)'],
        ];
    }

    #[DataProvider('unusableDirectories')]
    public function testLogsOncePerFailingRequestWhenThePauseIsNotShared(?string $path, string $reason): void
    {
        touch($this->dir . '/file');
        $this->breakerDir = $path === null ? null : $this->dir . $path;
        $client = (new FakeHttpClient())->unreachable();
        $warning = sprintf(
            'ucowatchdog: collector unreachable and ' . $reason . '; sending is paused for this request only',
            $this->breakerDir,
        );

        $this->newRequest($client);
        $this->logError('One');
        $this->logError('Two');
        $this->assertSame([$warning], $this->warnings());

        $this->newRequest($client);
        $this->logError();
        $this->assertSame([$warning, $warning], $this->warnings());
        $this->assertSame([$this->dir . '/file'], glob($this->dir . '/*'));
    }

    #[DataProvider('unusableDirectories')]
    public function testCannotShareWithoutAUsableDirectory(?string $path): void
    {
        touch($this->dir . '/file');
        $dir = $path === null ? null : $this->dir . $path;

        $this->assertTrue((new CircuitBreaker($dir, 60, self::DSN))->cannotShare());
        $this->assertFalse((new CircuitBreaker($dir, 0, self::DSN))->cannotShare());
        $this->assertSame([$this->dir . '/file'], glob($this->dir . '/*'));
    }

    public function testCheckingWhetherItCanShareDoesNotOpenIt(): void
    {
        $breaker = new CircuitBreaker($this->dir, 60, self::DSN);

        $this->assertFalse($breaker->cannotShare());
        $this->assertFalse($breaker->isOpen());

        $this->assertSame(FailureOutcome::Opened, $breaker->recordFailure());
        $this->assertFalse($breaker->cannotShare());
        $this->assertSame(FailureOutcome::AlreadyOpen, $breaker->recordFailure());
    }

    public function testDirectoryCreatedOrRemovedMeanwhileIsNoticed(): void
    {
        $dir = $this->dir . '/late';
        $breaker = new CircuitBreaker($dir, 60, self::DSN);
        $this->assertTrue($breaker->cannotShare());

        mkdir($dir);
        $this->assertFalse($breaker->cannotShare());

        // Not rmdir(), which clears PHP's stat cache
        exec('rmdir ' . escapeshellarg($dir));
        $this->assertTrue($breaker->cannotShare());
    }

    public function testExistingMarkerThatCannotBeRefreshedIsNotShared(): void
    {
        if (!is_file('/etc/passwd') || is_writable('/etc/passwd')) {
            $this->markTestSkipped('Needs a file that this user cannot touch');
        }
        $breaker = new CircuitBreaker($this->dir, 60, self::DSN);
        $breaker->recordFailure();
        $marker = $this->marker();
        unlink($marker);
        symlink('/etc/passwd', $marker);

        $this->assertTrue($breaker->cannotShare());
        $this->assertSame(FailureOutcome::NotShared, $breaker->recordFailure());
    }

    public function testMarkerThatCannotBeDeletedIsReportedAndKeepsItOpen(): void
    {
        $breaker = new CircuitBreaker($this->dir, 60, self::DSN);
        $breaker->recordFailure();
        $this->makeDirReadOnly();

        $this->assertTrue($breaker->cannotShare());
        $this->assertFalse((new CircuitBreaker($this->dir, 0, self::DSN))->cannotShare());
        $this->assertFalse($breaker->reset());
        $this->assertTrue($breaker->isOpen());

        chmod($this->dir, 0755);
        $this->assertFalse($breaker->cannotShare());
        $this->assertTrue($breaker->reset());
        $this->assertFalse($breaker->isOpen());
    }

    public function testMarkerDeletedMeanwhileByAnotherRequestCountsAsClosed(): void
    {
        $breaker = new CircuitBreaker($this->dir, 60, self::DSN);
        $breaker->recordFailure();
        $marker = $this->marker();
        $this->makeDirReadOnly();

        $unlinkFailed = false;
        // Runs when unlink() fails, despite the @
        set_error_handler(function () use ($marker, &$unlinkFailed): bool {
            $unlinkFailed = true;
            // Not chmod() and unlink(), which clear PHP's stat cache
            exec('chmod 755 ' . escapeshellarg($this->dir) . ' && rm -f ' . escapeshellarg($marker));

            return true;
        }, E_WARNING);
        try {
            $closed = $breaker->reset();
        } finally {
            restore_error_handler();
        }

        $this->assertTrue($unlinkFailed);
        $this->assertTrue($closed);
    }

    public function testResetWithoutAMarkerIsClosed(): void
    {
        $this->assertTrue((new CircuitBreaker($this->dir, 60, self::DSN))->reset());
        $this->assertTrue((new CircuitBreaker($this->dir, 0, self::DSN))->reset());
        $this->assertTrue((new CircuitBreaker(null, 60, self::DSN))->reset());
        $this->assertTrue((new WatchdogReporter(new WatchdogConfig()))->resetBreaker());
    }

    public function testFailedResetDoesNotAffectTheSend(): void
    {
        $breaker = new CircuitBreaker($this->dir, 60, self::DSN);
        $breaker->recordFailure();
        touch($this->marker(), time() - 61);
        $this->makeDirReadOnly();
        $client = new FakeHttpClient();

        $response = (new BreakerHttpClient($client, $breaker))
            ->sendRequest(new Request(), new Options(['dsn' => self::DSN]));
        $this->assertSame(200, $response->getStatusCode());

        touch($this->marker(), time() - 61);
        self::$logged = [];
        $this->newRequest($client);
        $this->logError();

        $this->assertSame(2, $client->attempts);
        $this->assertSame([], self::$logged);
        $this->assertTrue($this->reporter->isBreakerOpen());
        $this->assertFalse($this->reporter->resetBreaker());
    }

    public function testMarkerIsIgnoredWithoutATtl(): void
    {
        $client = (new FakeHttpClient())->unreachable();
        $this->newRequest($client);
        $this->logError();
        $marker = $this->marker();
        touch($marker, 1000);
        self::$logged = [];

        $this->newRequest($client, ttl: 0);
        $this->logError();
        $this->newRequest(new FakeHttpClient(), ttl: 0);
        $this->logError();
        $this->reporter->resetBreaker();

        $this->assertSame(2, $client->attempts);
        $this->assertSame([], $this->warnings());
        clearstatcache();
        $this->assertSame(1000, filemtime($marker));
    }

    public function testNoWarningWithoutATtlOrADirectory(): void
    {
        $this->breakerDir = null;

        $this->newRequest((new FakeHttpClient())->unreachable(), ttl: 0);
        $this->logError();

        $this->assertSame([], $this->warnings());
    }

    public function testBreakerStateIsVisibleAndResettable(): void
    {
        $client = (new FakeHttpClient())->unreachable();
        $this->newRequest($client);
        $this->assertFalse($this->reporter->isBreakerOpen());
        $this->logError();

        $this->newRequest($client);
        $this->assertTrue($this->reporter->isBreakerOpen());
        $this->reporter->resetBreaker();
        $this->assertFalse($this->reporter->isBreakerOpen());
        $this->logError();

        $this->assertSame(2, $client->attempts);
    }

    /**
     * @return string[]
     */
    private function warnings(): array
    {
        return array_values(preg_replace(
            '/^.*(?=ucowatchdog: )/',
            '',
            preg_grep('/ucowatchdog: collector unreachable/', self::$logged) ?: [],
        ));
    }

    private function makeDirReadOnly(): void
    {
        chmod($this->dir, 0555);
        if (is_writable($this->dir)) {
            $this->markTestSkipped('Directory permissions do not apply to root');
        }
    }

    private function marker(): string
    {
        $files = glob($this->dir . '/*') ?: [];
        $this->assertCount(1, $files, 'Expected a single breaker marker');

        return $files[0];
    }

    private function newRequest(FakeHttpClient $client, int $ttl = 60): void
    {
        $this->reporter = new WatchdogReporter(
            new WatchdogConfig(dsn: self::DSN, breakerTtl: $ttl, breakerDir: $this->breakerDir),
            null,
            $client,
        );
    }

    private function logError(string $message = 'Boom'): void
    {
        $this->reporter->handleLog(Logger::ERR, $message);
        $this->reporter->finishRequest();
    }
}
