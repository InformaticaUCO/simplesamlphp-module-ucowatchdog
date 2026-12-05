<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog\Logger;

use SimpleSAML\Logger;

/**
 * Decides which log lines of a request become events and which become breadcrumbs.
 */
final class LogCapture
{
    private const int MAX_BACKTRACE_LINES = 100;


    private readonly LogLineParser $parser;

    /**
     * Error waiting for the backtrace SimpleSAMLphp logs line by line after it.
     *
     * @var array{level: int, message: string, trackId: ?string, backtrace: string[]}|null
     */
    private ?array $held = null;

    private int $eventsSent = 0;

    /** Error::show() logs the uncaught exception again, which must not become another event. */
    private bool $exceptionHandled = false;


    public function __construct(
        private readonly LogSink $sink,
        private readonly int $logCaptureLevel,
        private readonly int $maxLogEventsPerRequest,
    ) {
        $this->parser = new LogLineParser();
    }


    /**
     * @param string $line   what LoggingHandlerInterface::log() receives
     * @param string $format what LoggingHandlerInterface::setLogFormat() received, if anything
     */
    public function log(int $level, string $line, string $format = ''): void
    {
        $this->parser->setFormat($format);
        ['message' => $message, 'trackId' => $trackId, 'stat' => $stat] = $this->parser->parse($line);
        if ($stat) {
            return;
        }

        if (LogLineParser::isBacktraceLine($message)) {
            if ($this->held !== null && count($this->held['backtrace']) < self::MAX_BACKTRACE_LINES) {
                $this->held['backtrace'][] = $message;
            }
            return;
        }

        $this->flush();

        if ($level <= $this->logCaptureLevel && !$this->exceptionHandled) {
            $this->held = ['level' => $level, 'message' => $message, 'trackId' => $trackId, 'backtrace' => []];
            return;
        }

        $this->addBreadcrumb($level, $message);
    }


    public function markExceptionHandled(): void
    {
        $this->exceptionHandled = true;
    }


    public function isExceptionHandled(): bool
    {
        return $this->exceptionHandled;
    }


    public function hasHeldEntry(): bool
    {
        return $this->held !== null;
    }


    public function flush(): void
    {
        $entry = $this->held;
        if ($entry === null) {
            return;
        }
        $this->held = null;

        if ($this->eventsSent < $this->maxLogEventsPerRequest) {
            $this->eventsSent++;
            $this->sink->sendEvent($entry['level'], $entry['message'], $entry['trackId'], $entry['backtrace']);
        }

        $this->addBreadcrumb($entry['level'], $entry['message']);
    }


    private function addBreadcrumb(int $level, string $message): void
    {
        if ($level < Logger::DEBUG) {
            $this->sink->addBreadcrumb($level, $message);
        }
    }
}
