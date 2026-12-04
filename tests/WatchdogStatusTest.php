<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Sentry\SentrySdk;
use SimpleSAML\Configuration;
use SimpleSAML\Logger;
use SimpleSAML\Logger\ErrorLogLoggingHandler;
use SimpleSAML\Module\ucowatchdog\Logger\WatchdogLoggingHandler;
use SimpleSAML\Module\ucowatchdog\Watchdog;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;
use SimpleSAML\Module\ucowatchdog\WatchdogStatus;

final class WatchdogStatusTest extends TestCase
{
    private const DSN = 'https://public@glitchtip.example.org/1';

    private string $breakerDir;

    protected function setUp(): void
    {
        $this->breakerDir = sys_get_temp_dir() . '/ucowatchdog-test-' . bin2hex(random_bytes(6));
        mkdir($this->breakerDir);

        Logger::setLogLevel(Logger::INFO);
        $config = Configuration::loadFromArray([]);
        $this->useReporter(new WatchdogConfig());
        Logger::setLoggingHandler(new WatchdogLoggingHandler($config, new CustomLoggingHandler($config)));
    }

    protected function tearDown(): void
    {
        Watchdog::reset();
        // Shutdown functions of the reporters built here must find no client
        SentrySdk::init();
        Logger::setLoggingHandler(null);
        Logger::setLogLevel(Logger::INFO);
        Configuration::clearInternalState();
        chmod($this->breakerDir, 0755);
        array_map('unlink', glob($this->breakerDir . '/*') ?: []);
        rmdir($this->breakerDir);
    }

    public function testReportingIsDisabledWithAnEmptyDsn(): void
    {
        $status = WatchdogStatus::read($this->useReporter(new WatchdogConfig(dsn: '')));

        $this->assertSame(WatchdogStatus::REPORTING_DISABLED, $status->reporting);
        $this->assertNull($status->reportingError);
    }

    public function testReportingIsEnabledWithAValidDsn(): void
    {
        $status = WatchdogStatus::read($this->useReporter(new WatchdogConfig(dsn: self::DSN)));

        $this->assertSame(WatchdogStatus::REPORTING_ENABLED, $status->reporting);
        $this->assertNull($status->reportingError);
    }

    public function testReportingFailedWithAMalformedDsn(): void
    {
        $status = WatchdogStatus::read($this->useReporter(new WatchdogConfig(dsn: 'not-a-dsn')));

        $this->assertSame(WatchdogStatus::REPORTING_FAILED, $status->reporting);
        $this->assertStringContainsString('DSN must contain a scheme', (string) $status->reportingError);
        $this->assertStringNotContainsString('not-a-dsn', (string) $status->reportingError);
    }

    public function testBreakerIsClosedUntilASendFails(): void
    {
        $reporter = $this->useReporter(
            new WatchdogConfig(dsn: self::DSN, breakerTtl: 45, breakerDir: $this->breakerDir),
            (new FakeHttpClient())->unreachable(),
        );

        $before = WatchdogStatus::read($reporter);
        $reporter->handleException(new RuntimeException('collector down'));
        $after = WatchdogStatus::read($reporter);

        $this->assertFalse($before->breakerOpen);
        $this->assertTrue($after->breakerOpen);
        $this->assertSame(45, $after->breakerTtl);
    }

    /**
     * @return array<string, array{string, int, ?string, bool}>
     */
    public static function breakerDirectories(): array
    {
        return [
            'usable' => [self::DSN, 60, '', false],
            'missing' => [self::DSN, 60, '/missing', true],
            'none' => [self::DSN, 60, null, true],
            'missing, without a TTL' => [self::DSN, 0, '/missing', false],
            'none, without a TTL' => [self::DSN, 0, null, false],
            'missing, reporting disabled' => ['', 60, '/missing', false],
            'missing, reporting failed' => ['not-a-dsn', 60, '/missing', false],
        ];
    }

    #[DataProvider('breakerDirectories')]
    public function testTellsWhenThePauseCannotBeShared(string $dsn, int $ttl, ?string $path, bool $expected): void
    {
        $dir = $path === null ? null : $this->breakerDir . $path;

        $status = WatchdogStatus::read(
            $this->useReporter(new WatchdogConfig(dsn: $dsn, breakerTtl: $ttl, breakerDir: $dir)),
        );

        $this->assertSame($expected, $status->breakerNotShared);
        $this->assertSame($dir, $status->breakerDir);
        $this->assertSame([], glob($this->breakerDir . '/*'));
    }

    public function testTellsWhenTheMarkerCannotBeDeleted(): void
    {
        $reporter = $this->useReporter(
            new WatchdogConfig(dsn: self::DSN, breakerDir: $this->breakerDir),
            (new FakeHttpClient())->unreachable(),
        );
        $reporter->handleException(new RuntimeException('collector down'));
        $this->assertFalse(WatchdogStatus::read($reporter)->breakerNotShared);

        chmod($this->breakerDir, 0555);
        if (is_writable($this->breakerDir)) {
            $this->markTestSkipped('Directory permissions do not apply to root');
        }

        $this->assertTrue(WatchdogStatus::read($reporter)->breakerNotShared);
    }

    public function testBreakerOpenedByTheLineThatCreatesTheHandlerIsReported(): void
    {
        Configuration::setPreLoadedConfig(Configuration::loadFromArray([
            'logging.handler' => WatchdogLoggingHandler::class,
            'logging.level' => Logger::DEBUG,
        ], '[ARRAY]', 'simplesaml'), 'config.php');
        Logger::setLoggingHandler(null);
        $reporter = $this->useReporter(
            new WatchdogConfig(
                dsn: self::DSN,
                innerLoggingHandler: CustomLoggingHandler::class,
                breakerDir: $this->breakerDir,
            ),
            (new FakeHttpClient())->unreachable(),
        );
        $reporter->handleLog(Logger::ERR, 'held until the next line');
        $this->assertFalse($reporter->isBreakerOpen());

        $this->assertTrue(WatchdogStatus::read($reporter)->breakerOpen);
    }

    public function testInnerHandlerInUseIsTheRealOneNotTheConfiguredOne(): void
    {
        $status = WatchdogStatus::read($this->useReporter(new WatchdogConfig(innerLoggingHandler: 'syslog')));

        $this->assertSame(WatchdogStatus::LOGGING_IN_USE, $status->logging);
        $this->assertSame(WatchdogLoggingHandler::class, $status->loggingHandler);
        $this->assertSame(CustomLoggingHandler::class, $status->innerLoggingHandler);
        $this->assertNull($status->loggingError);
    }

    public function testRejectedInnerHandlerHasTheReasonAndTheFallback(): void
    {
        $config = Configuration::loadFromArray([]);
        $reporter = $this->useReporter(new WatchdogConfig(innerLoggingHandler: 'sylog'));
        try {
            new WatchdogLoggingHandler($config);
            $this->fail('The inner handler was accepted');
        } catch (InvalidArgumentException) {
            Logger::setLoggingHandler(new ErrorLogLoggingHandler($config));
        }

        $status = WatchdogStatus::read($reporter);

        $this->assertSame(WatchdogStatus::LOGGING_REJECTED, $status->logging);
        $this->assertSame(ErrorLogLoggingHandler::class, $status->loggingHandler);
        $this->assertNull($status->innerLoggingHandler);
        $this->assertStringContainsString("'sylog'", (string) $status->loggingError);
    }

    public function testWatchdogHandlerNotConfiguredHasTheHandlerInUse(): void
    {
        Logger::setLoggingHandler(new ErrorLogLoggingHandler(Configuration::loadFromArray([])));

        $status = WatchdogStatus::read(Watchdog::reporter());

        $this->assertSame(WatchdogStatus::LOGGING_NOT_IN_USE, $status->logging);
        $this->assertSame(ErrorLogLoggingHandler::class, $status->loggingHandler);
        $this->assertNull($status->innerLoggingHandler);
        $this->assertNull($status->loggingError);
    }

    public function testLoggingHandlerIsNullWhileSimpleSamlphpHasNone(): void
    {
        Logger::setLoggingHandler(null);
        // Logger defers every line meanwhile, so it creates no handler
        $initializing = new ReflectionProperty(Logger::class, 'initializing');
        $initializing->setValue(null, true);

        try {
            $status = WatchdogStatus::read(Watchdog::reporter());
        } finally {
            $initializing->setValue(null, false);
            // Otherwise the deferred line is logged at shutdown, without a configuration
            Logger::setLoggingHandler(new CustomLoggingHandler(Configuration::loadFromArray([])));
            Logger::flush();
        }

        $this->assertSame(WatchdogStatus::LOGGING_NOT_IN_USE, $status->logging);
        $this->assertNull($status->loggingHandler);
    }

    public function testCarriesTheDisplayedConfiguration(): void
    {
        $status = WatchdogStatus::read($this->useReporter(new WatchdogConfig(
            environment: 'staging',
            release: 'idp@2.5.0',
            sendDefaultPii: true,
            ignoredErrorCodes: ['NOSTATE'],
        )));

        $this->assertSame('staging', $status->environment);
        $this->assertSame('idp@2.5.0', $status->release);
        $this->assertTrue($status->sendDefaultPii);
        $this->assertSame(['NOSTATE'], $status->ignoredErrorCodes);
    }

    /**
     * @return array<string, array{?array<string, mixed>, ?bool}>
     */
    public static function errorReportingOptions(): array
    {
        return [
            'not set' => [[], true],
            'on' => [['errorreporting' => true], true],
            'off' => [['errorreporting' => false], false],
            'no configuration given' => [null, null],
        ];
    }

    /**
     * @param ?array<string, mixed> $options
     */
    #[DataProvider('errorReportingOptions')]
    public function testErrorReportingForm(?array $options, ?bool $expected): void
    {
        $config = $options === null ? null : Configuration::loadFromArray($options);

        $this->assertSame($expected, WatchdogStatus::read(Watchdog::reporter(), $config)->errorReportingFormEnabled);
    }

    private function useReporter(WatchdogConfig $config, ?FakeHttpClient $httpClient = null): WatchdogReporter
    {
        $reporter = new WatchdogReporter($config, httpClient: $httpClient);
        // The logging handler takes it from the holder
        Watchdog::install($reporter);

        return $reporter;
    }
}
