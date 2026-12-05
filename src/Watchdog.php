<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog;

/**
 * The module's only static state: SimpleSAMLphp calls the hooks as plain
 * functions and builds the logging handler itself.
 */
final class Watchdog
{
    private static ?WatchdogReporter $reporter = null;

    /** Kept here: SimpleSAMLphp discards the logging handler whose constructor throws. */
    private static ?string $innerHandlerError = null;


    public static function reporter(): WatchdogReporter
    {
        if (self::$reporter === null) {
            // Disabled stand-ins: a line logged while loading or building must not start over
            self::$reporter = new WatchdogReporter(new WatchdogConfig());
            $config = WatchdogConfig::load();
            self::$reporter = new WatchdogReporter(
                new WatchdogConfig(innerLoggingHandler: $config->innerLoggingHandler),
            );
            self::$reporter = new WatchdogReporter($config);
        }

        return self::$reporter;
    }


    public static function innerHandlerError(): ?string
    {
        return self::$innerHandlerError;
    }


    public static function setInnerHandlerError(?string $error): void
    {
        self::$innerHandlerError = $error;
    }


    /**
     * @internal for the tests
     */
    public static function install(WatchdogReporter $reporter): void
    {
        self::$reporter = $reporter;
    }


    /**
     * @internal for the tests
     */
    public static function reset(): void
    {
        self::$reporter = null;
        self::$innerHandlerError = null;
    }
}
