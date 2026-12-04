<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SimpleSAML\Configuration;
use SimpleSAML\Logger;
use SimpleSAML\Logger\ErrorLogLoggingHandler;
use SimpleSAML\Module\ucowatchdog\Logger\WatchdogLoggingHandler;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;

require_once __DIR__ . '/../hooks/hook_sanitycheck.php';

final class SanityCheckHookTest extends TestCase
{
    protected function setUp(): void
    {
        $config = Configuration::loadFromArray([]);
        Logger::setLoggingHandler(new WatchdogLoggingHandler($config, new CustomLoggingHandler($config)));
        WatchdogReporter::resetForTests();
    }

    protected function tearDown(): void
    {
        WatchdogReporter::resetForTests();
        Logger::setLoggingHandler(null);
    }

    public function testEmptyDsnIsInfoNotError(): void
    {
        WatchdogReporter::init(new WatchdogConfig(dsn: ''));

        $hookinfo = $this->runHook();

        $this->assertSame([], $hookinfo['errors']);
        $this->assertSame([
            '[ucowatchdog] Error reporting disabled (SENTRY_DSN / dsn is empty)',
            '[ucowatchdog] Inner logging handler: ' . CustomLoggingHandler::class,
        ], $hookinfo['info']);
    }

    public function testMalformedDsnIsErrorWithReason(): void
    {
        WatchdogReporter::init(new WatchdogConfig(dsn: 'not-a-dsn'));

        $hookinfo = $this->runHook();

        $this->assertSame(
            ['[ucowatchdog] Inner logging handler: ' . CustomLoggingHandler::class],
            $hookinfo['info'],
        );
        $this->assertCount(1, $hookinfo['errors']);
        $this->assertStringContainsString('DSN must contain a scheme', $hookinfo['errors'][0]);
        $this->assertStringNotContainsString('not-a-dsn', $hookinfo['errors'][0]);
    }

    public function testRejectedInnerHandlerIsErrorWithReason(): void
    {
        $config = Configuration::loadFromArray([]);
        WatchdogReporter::init(new WatchdogConfig(innerLoggingHandler: 'sylog'));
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
