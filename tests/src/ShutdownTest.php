<?php

declare(strict_types=1);

namespace SimpleSAML\Test\Module\ucowatchdog;

use PHPUnit\Framework\TestCase;

/**
 * Runs each request in its own process: only a real shutdown shows what its functions do.
 */
final class ShutdownTest extends TestCase
{
    public function testEventsAreSentAfterAFatalErrorThatLeftTheGuardSet(): void
    {
        $sent = $this->request('fatal-error-inside-the-guard.php');

        $this->assertCount(3, $sent);
        $this->assertSame(['finish', 'Captured before the fatal error'], array_slice($sent, 0, 2));
        $this->assertStringContainsString('Cannot redeclare', $sent[2]);
    }


    public function testErrorLoggedDuringShutdownIsSentToo(): void
    {
        $this->assertSame(
            ['Logged during the request', 'Logged during shutdown'],
            $this->request('error-logged-during-shutdown.php'),
        );
    }


    /**
     * @return string[] what the script printed: one line for each event sent and for the finished response
     */
    private function request(string $script): array
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/../fixtures/' . $script],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        return $output === '' ? [] : explode("\n", rtrim($output, "\n"));
    }
}
