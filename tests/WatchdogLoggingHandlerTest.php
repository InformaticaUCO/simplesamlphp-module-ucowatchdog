<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SimpleSAML\Configuration;
use SimpleSAML\Logger;
use SimpleSAML\Logger\LoggingHandlerInterface;
use SimpleSAML\Module\ucowatchdog\Logger\WatchdogLoggingHandler;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;

final class WatchdogLoggingHandlerTest extends TestCase
{
    protected function setUp(): void
    {
        WatchdogReporter::resetForTests();
    }

    protected function tearDown(): void
    {
        WatchdogReporter::resetForTests();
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
        $handler->log(Logger::ERR, 'Dec  4 08:00:00 simplesamlphp ERR [abcdef1234] Boom');

        $this->assertSame('%date %level %msg', $inner->format);
        $this->assertCount(1, $inner->entries);
        $this->assertSame(Logger::ERR, $inner->entries[0]['level']);
        $this->assertSame('Dec  4 08:00:00 simplesamlphp ERR [abcdef1234] Boom', $inner->entries[0]['message']);
    }

    public function testHandleExceptionSetsDeduplicationFlagEvenWhenDisabled(): void
    {
        WatchdogReporter::init(new WatchdogConfig(dsn: ''));
        $this->assertFalse(WatchdogReporter::isExceptionHandled());

        WatchdogReporter::handleException(new RuntimeException('Test'));

        $this->assertTrue(WatchdogReporter::isExceptionHandled());
    }
}
