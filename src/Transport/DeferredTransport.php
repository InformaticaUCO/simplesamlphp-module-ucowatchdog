<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog\Transport;

use Closure;
use Sentry\Event;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Throwable;

/**
 * Holds events until drain(), which finishes the response before sending them.
 * Without a way to finish the response it sends on capture.
 */
final class DeferredTransport implements TransportInterface
{
    /** @var \Sentry\Event[] */
    private array $queue = [];

    private bool $drained = false;

    private bool $finished = false;


    public function __construct(
        private readonly TransportInterface $inner,
        private readonly ?Closure $finishResponse,
    ) {
    }


    public function send(Event $event): Result
    {
        if ($this->finishResponse === null) {
            return $this->inner->send($event);
        }

        $this->queue[] = $event;
        if ($this->drained) {
            // Captured by a later shutdown function: nothing else would send it
            $this->drain();
        }

        return new Result(ResultStatus::unknown(), $event);
    }


    public function drain(): void
    {
        $this->drained = true;
        if ($this->queue === [] || $this->finishResponse === null) {
            return;
        }

        if (!$this->finished) {
            $this->finished = true;
            try {
                ($this->finishResponse)();
            } catch (Throwable) {
                // Send anyway, as when the response cannot be finished
            }
        }

        while (($event = array_shift($this->queue)) !== null) {
            try {
                $this->inner->send($event);
            } catch (Throwable) {
                // Never surface a reporting failure
            }
        }
    }


    public function close(?int $timeout = null): Result
    {
        return $this->inner->close($timeout);
    }
}
