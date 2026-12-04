<?php

declare(strict_types=1);

use Sentry\Event;
use Sentry\State\Scope;
use SimpleSAML\Logger;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;
use Tests\SimpleSAML\Module\ucowatchdog\RecordingTransport;

use function Sentry\configureScope;

require __DIR__ . '/../../vendor/autoload.php';

$reporter = new WatchdogReporter(
    new WatchdogConfig(dsn: 'https://key@glitchtip.example.org/1', breakerTtl: 0),
    new RecordingTransport(static function (Event $event): void {
        echo $event->getMessage() ?? $event->getExceptions()[0]->getValue(), "\n";
    }),
    finishResponse: static function (): void {
        echo "finish\n";
    },
);

$reporter->handleLog(Logger::ERR, 'Captured before the fatal error');
$reporter->handleLog(Logger::ERR, 'Being captured during the fatal error');

configureScope(static function (Scope $scope): void {
    $scope->addEventProcessor(static function (Event $event): Event {
        static $failed = false;
        if (!$failed) {
            $failed = true;
            eval('function ucowatchdog_declared_twice() {} function ucowatchdog_declared_twice() {}');
        }

        return $event;
    });
});

$reporter->handleLog(Logger::INFO, 'Sends the error held');
