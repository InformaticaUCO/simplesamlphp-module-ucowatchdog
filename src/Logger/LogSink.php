<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog\Logger;

/**
 * Where LogCapture sends what it decides to report. Implementations must not throw.
 */
interface LogSink
{
    /**
     * @param string[] $backtrace
     */
    public function sendEvent(int $level, string $message, ?string $trackId, array $backtrace): void;


    public function addBreadcrumb(int $level, string $message): void;
}
