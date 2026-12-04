<?php

declare(strict_types=1);

use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use SimpleSAML\Configuration;
use SimpleSAML\Error\Error;
use SimpleSAML\Error\ErrorCodes;
use SimpleSAML\Error\NoState;
use SimpleSAML\Logger;
use SimpleSAML\Module\ucowatchdog\Logger\WatchdogLoggingHandler;
use SimpleSAML\Module\ucowatchdog\Watchdog;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;
use SimpleSAML\Session;
use Tests\SimpleSAML\Module\ucowatchdog\CustomLoggingHandler;
use Tests\SimpleSAML\Module\ucowatchdog\RecordingTransport;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../../hooks/hook_exception_handler.php';

// The session cookie is set after the first event is printed
ob_start();

Configuration::setPreLoadedConfig(Configuration::loadFromArray([
    'logging.handler' => WatchdogLoggingHandler::class,
    'errors.show_function' => [
        new class () {
            public function show(): never
            {
                exit;
            }
        },
        'show',
    ],
]));

Watchdog::install(new WatchdogReporter(
    new WatchdogConfig(
        dsn: 'https://key@glitchtip.example.org/1',
        innerLoggingHandler: CustomLoggingHandler::class,
        breakerTtl: 0,
    ),
    new RecordingTransport(static function (Event $event): void {
        echo json_encode([
            'message' => $event->getMessage(),
            'exceptions' => array_map(
                static fn (ExceptionDataBag $exception): string => $exception->getType(),
                $event->getExceptions(),
            ),
            'breadcrumbs' => array_map(
                static fn (Breadcrumb $breadcrumb): ?string => $breadcrumb->getMessage(),
                $event->getBreadcrumbs(),
            ),
        ]), "\n";
    }),
));

if (isset($_GET['session'])) {
    Session::getSessionFromRequest();
}

Logger::notice('early notice');
Logger::error('early real error');

// What SimpleSAML\Error\ExceptionHandler does with an uncaught exception
$exception = isset($_GET['ignored']) ? new NoState() : new RuntimeException('Boom');
ucowatchdog_hook_exception_handler($exception);
($exception instanceof Error ? $exception : new Error(ErrorCodes::UNHANDLEDEXCEPTION, $exception))->show();
