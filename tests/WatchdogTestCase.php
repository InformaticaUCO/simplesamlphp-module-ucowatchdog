<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use Sentry\SentrySdk;
use SimpleSAML\Logger;
use SimpleSAML\Module\ucowatchdog\Watchdog;
use SimpleSAML\TestUtils\ClearStateTestCase;

/**
 * Also clears the global state of the module, the logger and the Sentry SDK before each test and after each class.
 */
abstract class WatchdogTestCase extends ClearStateTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::clearModuleState();
    }


    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();
        self::clearModuleState();
    }

    // Not an override of clearState(): ClearStateTestCase calls it as self::clearState()
    private static function clearModuleState(): void
    {
        Watchdog::reset();
        // Shutdown functions of the reporters built in the tests must find no client
        SentrySdk::init();
        Logger::setLoggingHandler(null);
        Logger::setLogLevel(Logger::INFO);
    }
}
