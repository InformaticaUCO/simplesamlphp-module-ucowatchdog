<?php

declare(strict_types=1);

use Sentry\Event;
use SimpleSAML\Logger;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;
use Tests\SimpleSAML\Module\ucowatchdog\RecordingTransport;

require __DIR__ . '/../../vendor/autoload.php';

$reporter = new WatchdogReporter(
    new WatchdogConfig(dsn: 'https://key@glitchtip.example.org/1', breakerTtl: 0),
    new RecordingTransport(static function (Event $event): void {
        echo $event->getMessage(), "\n";
    }),
);

$reporter->handleLog(Logger::ERR, 'Logged during the request');

register_shutdown_function(static function () use ($reporter): void {
    $reporter->handleLog(Logger::ERR, 'Logged during shutdown');
});
