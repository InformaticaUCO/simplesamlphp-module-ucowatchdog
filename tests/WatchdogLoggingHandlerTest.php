<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\Event;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use SimpleSAML\Configuration;
use SimpleSAML\Logger;
use SimpleSAML\Logger\ErrorLogLoggingHandler;
use SimpleSAML\Logger\FileLoggingHandler;
use SimpleSAML\Logger\LoggingHandlerInterface;
use SimpleSAML\Logger\StandardErrorLoggingHandler;
use SimpleSAML\Logger\SyslogLoggingHandler;
use SimpleSAML\Module\ucowatchdog\Logger\WatchdogLoggingHandler;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;
use stdClass;

final class WatchdogLoggingHandlerTest extends TestCase
{
    private const DSN = 'https://public@glitchtip.example.org/1';

    private string $logDir;

    private string $errorLog;

    protected function setUp(): void
    {
        $this->logDir = sys_get_temp_dir() . '/ucowatchdog-test-' . bin2hex(random_bytes(6)) . '/';
        mkdir($this->logDir);
        $this->errorLog = (string) ini_set('error_log', $this->logDir . 'php.log');
        WatchdogReporter::resetForTests();
    }

    protected function tearDown(): void
    {
        WatchdogReporter::resetForTests();
        Logger::setLoggingHandler(null);
        Configuration::clearInternalState();
        ini_set('error_log', $this->errorLog);
        array_map('unlink', glob($this->logDir . '*') ?: []);
        rmdir($this->logDir);
    }

    public function testDelegatesLogAndFormatToInnerHandler(): void
    {
        WatchdogReporter::init(new WatchdogConfig(dsn: ''));

        $inner = new class () implements LoggingHandlerInterface {
            /** @var array<int, array{level: int, message: string}> */
            public array $entries = [];
            public string $format = '';

            public function __construct(?Configuration $config = null)
            {
            }

            public function log(int $level, string $string): void
            {
                $this->entries[] = ['level' => $level, 'message' => $string];
            }

            public function setLogFormat(string $format): void
            {
                $this->format = $format;
            }
        };

        $config = Configuration::loadFromArray([]);
        $handler = new WatchdogLoggingHandler($config, $inner);

        $handler->setLogFormat('%date %level %msg');
        $handler->log(Logger::ERR, '%date %level Boom');

        $this->assertSame('%date %level %msg', $inner->format);
        $this->assertCount(1, $inner->entries);
        $this->assertSame(Logger::ERR, $inner->entries[0]['level']);
        $this->assertSame('%date %level Boom', $inner->entries[0]['message']);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function formatOrders(): array
    {
        return ['format set before the reporter starts' => [true], 'format set afterwards' => [false]];
    }

    #[DataProvider('formatOrders')]
    public function testMessageAndTrackIdAreExtractedWithTheLogFormat(bool $formatFirst): void
    {
        $events = [];
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('send')->willReturnCallback(static function (Event $event) use (&$events): Result {
            $events[] = [$event->getMessage(), $event->getTags()];

            return new Result(ResultStatus::success(), $event);
        });
        $config = $this->sspConfig();
        $handler = new WatchdogLoggingHandler($config, new CustomLoggingHandler($config));

        if ($formatFirst) {
            $handler->setLogFormat('%level %stat[%trackid] %msg');
        }
        WatchdogReporter::resetForTests();
        WatchdogReporter::init(new WatchdogConfig(dsn: self::DSN), $transport);
        if (!$formatFirst) {
            $handler->setLogFormat('%level %stat[%trackid] %msg');
        }

        $handler->log(Logger::ERR, '%level [abcdef1234] Boom');
        $handler->log(Logger::ERR, '%level STAT [abcdef1234] saml20-idp-SSO');
        WatchdogReporter::flushPendingLog();

        $this->assertSame([['Boom', ['source' => 'logger', 'track_id' => 'abcdef1234']]], $events);
    }

    /**
     * @return array<string, array{string, class-string}>
     */
    public static function validInnerHandlers(): array
    {
        return [
            'syslog' => ['syslog', SyslogLoggingHandler::class],
            'file' => ['file', FileLoggingHandler::class],
            'errorlog' => ['errorlog', ErrorLogLoggingHandler::class],
            'stderr' => ['stderr', StandardErrorLoggingHandler::class],
            'case-insensitive' => ['SysLog', SyslogLoggingHandler::class],
            'custom class' => [CustomLoggingHandler::class, CustomLoggingHandler::class],
            'leading backslash' => ['\\' . CustomLoggingHandler::class, CustomLoggingHandler::class],
        ];
    }

    /**
     * @param class-string $expected
     */
    #[DataProvider('validInnerHandlers')]
    public function testUsesTheConfiguredInnerHandler(string $name, string $expected): void
    {
        WatchdogReporter::init(new WatchdogConfig(innerLoggingHandler: $name));

        Logger::setLoggingHandler(new WatchdogLoggingHandler($this->sspConfig()));

        $this->assertSame([
            'logging_handler' => WatchdogLoggingHandler::class,
            'inner_logging_handler' => $expected,
            'inner_logging_handler_error' => null,
        ], WatchdogLoggingHandler::status());
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function invalidInnerHandlers(): array
    {
        $cases = [
            'unknown name' => ['sylog', 'unknown handler'],
            'class without the interface' => [stdClass::class, 'does not implement'],
            'itself' => [WatchdogLoggingHandler::class, 'cannot delegate to itself'],
            'itself, leading backslash' => ['\\' . WatchdogLoggingHandler::class, 'cannot delegate to itself'],
            'subclass of itself' => [ChildWatchdogLoggingHandler::class, 'cannot delegate to itself'],
        ];

        $data = [];
        foreach ($cases as $case => [$name, $reason]) {
            $data[$case . ', no DSN'] = [$name, $reason, ''];
            $data[$case . ', with DSN'] = [$name, $reason, self::DSN];
        }

        return $data;
    }

    #[DataProvider('invalidInnerHandlers')]
    public function testRejectsAnInvalidInnerHandler(string $name, string $reason, string $dsn): void
    {
        WatchdogReporter::init(new WatchdogConfig(dsn: $dsn, innerLoggingHandler: $name));

        try {
            new WatchdogLoggingHandler($this->sspConfig());
            $this->fail('The inner handler was accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString("'inner_logging_handler'", $e->getMessage());
            $this->assertStringContainsString("'" . $name . "'", $e->getMessage());
            $this->assertStringContainsString($reason, $e->getMessage());
        }
    }

    public function testSimpleSamlphpFallsBackToTheErrorLogWhenTheInnerHandlerIsRejected(): void
    {
        $this->useSimpleSamlphpLogger(WatchdogLoggingHandler::class, 'sylog');

        Logger::error('after the fallback');

        $this->assertInstanceOf(ErrorLogLoggingHandler::class, Logger::getLoggingHandler());
        $log = (string) file_get_contents($this->logDir . 'php.log');
        $this->assertMatchesRegularExpression("/CRIT .*'sylog' for the 'inner_logging_handler' option/", $log);
        $this->assertStringContainsString('after the fallback', $log);
        $this->assertFileDoesNotExist($this->logDir . 'simplesamlphp.log');
    }

    public function testStatusCreatesTheLoggerWhenNothingHasBeenLoggedYet(): void
    {
        $this->useSimpleSamlphpLogger(WatchdogLoggingHandler::class, 'sylog');

        $status = WatchdogLoggingHandler::status();

        $this->assertSame(ErrorLogLoggingHandler::class, $status['logging_handler']);
        $this->assertNull($status['inner_logging_handler']);
        $this->assertStringContainsString("'sylog'", (string) $status['inner_logging_handler_error']);
    }

    public function testStatusReportsAnInnerHandlerThatCannotBeCreated(): void
    {
        $this->useSimpleSamlphpLogger(WatchdogLoggingHandler::class, 'file', 'missing-dir/simplesamlphp.log');

        $status = WatchdogLoggingHandler::status();

        $this->assertSame(ErrorLogLoggingHandler::class, $status['logging_handler']);
        $this->assertNull($status['inner_logging_handler']);
        $this->assertStringContainsString('missing-dir', (string) $status['inner_logging_handler_error']);
    }

    public function testStatusReportsThatTheWatchdogHandlerIsNotInUse(): void
    {
        // Forgets the error of any handler rejected earlier in this process
        new WatchdogLoggingHandler($this->sspConfig(), new CustomLoggingHandler($this->sspConfig()));
        $this->useSimpleSamlphpLogger('errorlog', 'syslog');

        $this->assertSame([
            'logging_handler' => ErrorLogLoggingHandler::class,
            'inner_logging_handler' => null,
            'inner_logging_handler_error' => null,
        ], WatchdogLoggingHandler::status());
    }

    public function testHandleExceptionSetsDeduplicationFlagEvenWhenDisabled(): void
    {
        WatchdogReporter::init(new WatchdogConfig(dsn: ''));
        $this->assertFalse(WatchdogReporter::isExceptionHandled());

        WatchdogReporter::handleException(new RuntimeException('Test'));

        $this->assertTrue(WatchdogReporter::isExceptionHandled());
    }

    private function sspConfig(string $handler = 'stderr', string $logFile = 'simplesamlphp.log'): Configuration
    {
        return Configuration::loadFromArray([
            'logging.handler' => $handler,
            'logging.logfile' => $logFile,
            'loggingdir' => $this->logDir,
        ], '[ARRAY]', 'simplesaml');
    }

    private function useSimpleSamlphpLogger(
        string $handler,
        string $innerHandler,
        string $logFile = 'simplesamlphp.log',
    ): void {
        Configuration::setPreLoadedConfig($this->sspConfig($handler, $logFile), 'config.php');
        Configuration::setPreLoadedConfig(
            Configuration::loadFromArray(['inner_logging_handler' => $innerHandler]),
            'module_ucowatchdog.php',
        );
        Logger::setLoggingHandler(null);
    }
}
