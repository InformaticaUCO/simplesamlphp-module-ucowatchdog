<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Scope;
use SimpleSAML\Configuration;
use SimpleSAML\Logger;
use SimpleSAML\Logger\LoggingHandlerInterface;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;

use function Sentry\captureMessage;
use function Sentry\configureScope;

final class StopOnFailureHttpClientTest extends TestCase
{
    private const DSN = 'https://key@glitchtip.example.org/1';

    private const WARNING = 'ucowatchdog: collector unreachable, nothing else is sent in this request';

    /** @var string[] */
    public static array $logged = [];

    private WatchdogReporter $reporter;

    protected function setUp(): void
    {
        self::$logged = [];
        Logger::setLogLevel(Logger::INFO);
        Logger::setLoggingHandler(new class () implements LoggingHandlerInterface {
            public function __construct(?Configuration $config = null)
            {
            }

            public function log(int $level, string $string): void
            {
                StopOnFailureHttpClientTest::$logged[] = $string;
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

    public function testSeveralErrorsInOneRequestMakeOneAttempt(): void
    {
        $client = (new FakeHttpClient())->unreachable();

        $this->newRequest($client);
        $this->logError('One');
        $this->logError('Two');
        $this->reporter->handleException(new RuntimeException('Boom'));

        $this->assertSame(1, $client->attempts);
    }

    public function testNextRequestTriesAgain(): void
    {
        $client = (new FakeHttpClient())->unreachable();

        $this->newRequest($client);
        $this->logError();
        $this->logError();
        $this->newRequest($client);
        $this->logError();
        $this->logError();

        $this->assertSame(2, $client->attempts);
    }

    public function testServerErrorWithEmptyBodyStopsSending(): void
    {
        $client = new FakeHttpClient();
        $client->status = 503;

        $this->newRequest($client);
        $this->logError();
        $this->logError();

        $this->assertSame(1, $client->attempts);
    }

    public function testClientExceptionStopsSending(): void
    {
        $client = new FakeHttpClient();
        $client->throw = new RuntimeException('The cURL PHP extension must be enabled');

        $this->newRequest($client);
        $this->logError();
        $this->logError();

        $this->assertSame(1, $client->attempts);
    }

    public function testClientErrorDoesNotStopSending(): void
    {
        $client = new FakeHttpClient();
        $client->status = 400;

        $this->newRequest($client);
        $this->logError();
        $this->logError();

        $this->assertSame(2, $client->attempts);
        $this->assertSame([], $this->warnings());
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

        $this->assertSame(1, $client->attempts);
    }

    public function testSdkCaptureOutsideTheReporterIsGatedToo(): void
    {
        $client = (new FakeHttpClient())->unreachable();
        $this->newRequest($client);
        $this->logError();

        captureMessage('Fatal error captured by the SDK integration');

        $this->assertSame(1, $client->attempts);
    }

    public function testWarnsOncePerFailingRequest(): void
    {
        $client = (new FakeHttpClient())->unreachable();

        $this->newRequest($client);
        $this->logError('One');
        $this->logError('Two');
        $this->assertSame([self::WARNING], $this->warnings());

        $this->newRequest($client);
        $this->logError();
        $this->assertSame([self::WARNING, self::WARNING], $this->warnings());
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

    private function newRequest(FakeHttpClient $client): void
    {
        $this->reporter = new WatchdogReporter(new WatchdogConfig(dsn: self::DSN), null, $client);
    }

    private function logError(string $message = 'Boom'): void
    {
        $this->reporter->handleLog(Logger::ERR, $message);
        $this->reporter->finishRequest();
    }
}
