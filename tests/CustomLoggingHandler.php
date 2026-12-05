<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use SimpleSAML\Configuration;
use SimpleSAML\Logger\LoggingHandlerInterface;

final class CustomLoggingHandler implements LoggingHandlerInterface
{
    public function __construct(Configuration $config)
    {
    }


    public function log(int $level, string $string): void
    {
    }


    public function setLogFormat(string $format): void
    {
    }
}
