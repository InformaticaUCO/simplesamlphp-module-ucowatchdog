<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use PHPUnit\Framework\TestCase;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;

require_once __DIR__ . '/../hooks/hook_sanitycheck.php';

final class SanityCheckHookTest extends TestCase
{
    protected function setUp(): void
    {
        WatchdogReporter::resetForTests();
    }

    protected function tearDown(): void
    {
        WatchdogReporter::resetForTests();
    }

    public function testEmptyDsnIsInfoNotError(): void
    {
        WatchdogReporter::init(new WatchdogConfig(dsn: ''));

        $hookinfo = $this->runHook();

        $this->assertSame([], $hookinfo['errors']);
        $this->assertCount(1, $hookinfo['info']);
        $this->assertStringContainsString('disabled', $hookinfo['info'][0]);
    }

    public function testMalformedDsnIsErrorWithReason(): void
    {
        WatchdogReporter::init(new WatchdogConfig(dsn: 'not-a-dsn'));

        $hookinfo = $this->runHook();

        $this->assertSame([], $hookinfo['info']);
        $this->assertCount(1, $hookinfo['errors']);
        $this->assertStringContainsString('DSN must contain a scheme', $hookinfo['errors'][0]);
        $this->assertStringNotContainsString('not-a-dsn', $hookinfo['errors'][0]);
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
