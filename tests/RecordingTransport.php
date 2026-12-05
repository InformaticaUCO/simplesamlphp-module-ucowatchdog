<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use Closure;
use Sentry\Event;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

final class RecordingTransport implements TransportInterface
{
    /** @var \Sentry\Event[] */
    public array $events = [];


    /**
     * @param ?\Closure(\Sentry\Event): void $onSend
     */
    public function __construct(private readonly ?Closure $onSend = null)
    {
    }


    public function send(Event $event): Result
    {
        $this->events[] = $event;
        if ($this->onSend !== null) {
            ($this->onSend)($event);
        }

        return new Result(ResultStatus::success(), $event);
    }


    public function close(?int $timeout = null): Result
    {
        return new Result(ResultStatus::success());
    }
}
