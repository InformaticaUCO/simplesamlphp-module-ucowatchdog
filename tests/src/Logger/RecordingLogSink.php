<?php

declare(strict_types=1);

namespace SimpleSAML\Test\Module\ucowatchdog\Logger;

use SimpleSAML\Module\ucowatchdog\Logger\LogSink;

final class RecordingLogSink implements LogSink
{
    /** @var array<int, array<int, mixed>> */
    public array $calls = [];


    public function sendEvent(int $level, string $message, ?string $trackId, array $backtrace): void
    {
        $this->calls[] = ['event', $level, $message, $trackId, $backtrace];
    }


    public function addBreadcrumb(int $level, string $message): void
    {
        $this->calls[] = ['breadcrumb', $level, $message];
    }
}
