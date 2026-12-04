<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\SentrySdk;
use SimpleSAML\Configuration;
use SimpleSAML\Logger;
use SimpleSAML\Logger\ErrorLogLoggingHandler;
use SimpleSAML\Module\ucowatchdog\Logger\WatchdogLoggingHandler;
use SimpleSAML\Module\ucowatchdog\Watchdog;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;

require_once __DIR__ . '/../hooks/hook_sanitycheck.php';

final class SanityCheckHookTest extends TestCase
{
    private const DSN = 'https://public@glitchtip.example.org/1';

    protected function setUp(): void
    {
        Watchdog::install(new WatchdogReporter(new WatchdogConfig()));
        $config = Configuration::loadFromArray([]);
        Logger::setLoggingHandler(new WatchdogLoggingHandler($config, new CustomLoggingHandler($config)));
    }

    protected function tearDown(): void
    {
        Watchdog::reset();
        // Shutdown functions of the reporters built here must find no client
        SentrySdk::init();
        Logger::setLoggingHandler(null);
    }

    public function testEmptyDsnIsInfoNotError(): void
    {
        Watchdog::install(new WatchdogReporter(new WatchdogConfig(dsn: '')));

        $hookinfo = $this->runHook();

        $this->assertSame([], $hookinfo['errors']);
        $this->assertSame([
            '[ucowatchdog] Error reporting disabled (SENTRY_DSN / dsn is empty)',
            '[ucowatchdog] Inner logging handler: ' . CustomLoggingHandler::class,
        ], $hookinfo['info']);
    }

    public function testValidDsnIsInfoWithTheEnvironment(): void
    {
        Watchdog::install(new WatchdogReporter(
            new WatchdogConfig(dsn: self::DSN, environment: 'staging', breakerDir: sys_get_temp_dir()),
        ));

        $hookinfo = $this->runHook();

        $this->assertSame([], $hookinfo['errors']);
        $this->assertSame('[ucowatchdog] Error reporting enabled (environment: staging)', $hookinfo['info'][0]);
    }

    public function testMalformedDsnIsErrorWithReason(): void
    {
        Watchdog::install(new WatchdogReporter(new WatchdogConfig(dsn: 'not-a-dsn')));

        $hookinfo = $this->runHook();

        $this->assertSame(
            ['[ucowatchdog] Inner logging handler: ' . CustomLoggingHandler::class],
            $hookinfo['info'],
        );
        $this->assertCount(1, $hookinfo['errors']);
        $this->assertStringContainsString('DSN must contain a scheme', $hookinfo['errors'][0]);
        $this->assertStringNotContainsString('not-a-dsn', $hookinfo['errors'][0]);
    }

    public function testBreakerDirectoryThatCannotBeWrittenIsError(): void
    {
        $dir = __FILE__ . '/cache';
        Watchdog::install(new WatchdogReporter(new WatchdogConfig(dsn: self::DSN, breakerDir: $dir)));

        $this->assertSame([
            '[ucowatchdog] The pause after a failed send does not work properly: '
                . 'the circuit breaker directory ' . $dir . ', or the marker file in it, is not writable',
        ], $this->runHook()['errors']);
    }

    public function testBreakerMarkerThatCannotBeDeletedIsError(): void
    {
        $dir = sys_get_temp_dir() . '/ucowatchdog-test-' . bin2hex(random_bytes(6));
        mkdir($dir);

        try {
            $reporter = new WatchdogReporter(
                new WatchdogConfig(dsn: self::DSN, breakerDir: $dir),
                httpClient: (new FakeHttpClient())->unreachable(),
            );
            Watchdog::install($reporter);
            $reporter->handleException(new RuntimeException('collector down'));
            $this->assertSame([], $this->runHook()['errors']);

            chmod($dir, 0555);
            if (is_writable($dir)) {
                $this->markTestSkipped('Directory permissions do not apply to root');
            }

            $this->assertSame([
                '[ucowatchdog] The pause after a failed send does not work properly: '
                    . 'the circuit breaker directory ' . $dir . ', or the marker file in it, is not writable',
            ], $this->runHook()['errors']);
        } finally {
            chmod($dir, 0755);
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }

    public function testNoBreakerDirectoryIsError(): void
    {
        Watchdog::install(new WatchdogReporter(new WatchdogConfig(dsn: self::DSN)));

        $this->assertSame([
            '[ucowatchdog] The pause after a failed send does not work properly: '
                . 'the circuit breaker has no directory (neither breaker_dir nor cachedir is set)',
        ], $this->runHook()['errors']);
    }

    public function testNoBreakerDirectoryIsFineWithoutATtl(): void
    {
        Watchdog::install(new WatchdogReporter(new WatchdogConfig(dsn: self::DSN, breakerTtl: 0)));

        $this->assertSame([], $this->runHook()['errors']);
    }

    public function testRejectedInnerHandlerIsErrorWithReason(): void
    {
        $config = Configuration::loadFromArray([]);
        Watchdog::install(new WatchdogReporter(new WatchdogConfig(innerLoggingHandler: 'sylog')));
        try {
            new WatchdogLoggingHandler($config);
            $this->fail('The inner handler was accepted');
        } catch (InvalidArgumentException) {
            Logger::setLoggingHandler(new ErrorLogLoggingHandler($config));
        }

        $hookinfo = $this->runHook();

        $this->assertCount(1, $hookinfo['info']);
        $this->assertCount(1, $hookinfo['errors']);
        $this->assertStringContainsString("'sylog'", $hookinfo['errors'][0]);
        $this->assertStringContainsString(ErrorLogLoggingHandler::class, $hookinfo['errors'][0]);
    }

    public function testWatchdogHandlerNotInUseIsInfo(): void
    {
        Logger::setLoggingHandler(new ErrorLogLoggingHandler(Configuration::loadFromArray([])));

        $hookinfo = $this->runHook();

        $this->assertSame([], $hookinfo['errors']);
        $this->assertCount(2, $hookinfo['info']);
        $this->assertStringContainsString('Inner logging handler not in use', $hookinfo['info'][1]);
        $this->assertStringContainsString(ErrorLogLoggingHandler::class, $hookinfo['info'][1]);
    }

    public function testWorksWithoutSimpleSamlphpConfiguration(): void
    {
        Configuration::clearInternalState();
        Configuration::setConfigDir(__DIR__ . '/missing');

        try {
            $hookinfo = $this->runHook();
        } finally {
            Configuration::clearInternalState();
        }

        $this->assertSame([], $hookinfo['errors']);
        $this->assertCount(2, $hookinfo['info']);
    }

    /**
     * @return array{info: string[], errors: string[]}
     */
    private function runHook(): array
    {
        $hookinfo = ['info' => [], 'errors' => []];
        ucowatchdog_hook_sanitycheck($hookinfo);

        return $hookinfo;
    }
}
