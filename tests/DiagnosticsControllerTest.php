<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use PHPUnit\Framework\TestCase;
use SimpleSAML\Configuration;
use SimpleSAML\Logger;
use SimpleSAML\Logger\LoggingHandlerInterface;
use SimpleSAML\Module\admin\Controller\Menu;
use SimpleSAML\Module\ucowatchdog\Controller\DiagnosticsController;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;
use SimpleSAML\Utils;
use Symfony\Component\HttpFoundation\Request;

final class DiagnosticsControllerTest extends TestCase
{
    protected function setUp(): void
    {
        WatchdogReporter::resetForTests();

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

    public function testJsonStatusReportsFailedInit(): void
    {
        WatchdogReporter::init(new WatchdogConfig(dsn: 'not-a-dsn'));

        $status = $this->jsonStatus();

        $this->assertFalse($status['enabled']);
        $this->assertStringContainsString('DSN must contain a scheme', $status['init_error']);
    }

    public function testJsonStatusHasNoInitErrorWhenDsnIsEmpty(): void
    {
        WatchdogReporter::init(new WatchdogConfig(dsn: ''));

        $status = $this->jsonStatus();

        $this->assertFalse($status['enabled']);
        $this->assertArrayHasKey('init_error', $status);
        $this->assertNull($status['init_error']);
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonStatus(): array
    {
        $controller = new DiagnosticsController(
            Configuration::loadFromArray([]),
            $this->createStub(Utils\Auth::class),
            new Menu(),
        );

        $response = $controller->index(new Request(['format' => 'json']));

        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
