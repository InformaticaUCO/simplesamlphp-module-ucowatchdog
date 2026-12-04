<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog\Logger;

use InvalidArgumentException;
use SimpleSAML\Configuration;
use SimpleSAML\Logger;
use SimpleSAML\Logger\ErrorLogLoggingHandler;
use SimpleSAML\Logger\FileLoggingHandler;
use SimpleSAML\Logger\LoggingHandlerInterface;
use SimpleSAML\Logger\StandardErrorLoggingHandler;
use SimpleSAML\Logger\SyslogLoggingHandler;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;
use Throwable;

/**
 * SimpleSAMLphp LoggingHandlerInterface decorator that preserves normal logging
 * (FileLoggingHandler by default) while initializing GlitchTip/Sentry early,
 * recording breadcrumbs, and forwarding error/critical log messages.
 */
class WatchdogLoggingHandler implements LoggingHandlerInterface
{
    private const KNOWN_HANDLERS = [
        'syslog' => SyslogLoggingHandler::class,
        'file' => FileLoggingHandler::class,
        'errorlog' => ErrorLogLoggingHandler::class,
        'stderr' => StandardErrorLoggingHandler::class,
    ];

    /** Kept for the diagnostics: SimpleSAMLphp discards the handler whose constructor throws. */
    private static ?string $innerHandlerError = null;

    private LoggingHandlerInterface $innerHandler;

    private LogLineParser $parser;

    public function __construct(Configuration $config, ?LoggingHandlerInterface $innerHandler = null)
    {
        self::$innerHandlerError = null;
        $this->parser = new LogLineParser();

        WatchdogReporter::init();

        if ($innerHandler !== null) {
            $this->innerHandler = $innerHandler;
            return;
        }

        $innerName = WatchdogReporter::getConfig()->innerLoggingHandler;
        try {
            $this->innerHandler = $this->createInnerHandler($innerName, $config);
        } catch (Throwable $e) {
            self::$innerHandlerError = $e->getMessage();
            throw $e;
        }
    }

    public function log(int $level, string $string): void
    {
        // Always write to the primary log handler first
        $this->innerHandler->log($level, $string);

        // Forward breadcrumbs / error-level entries to GlitchTip/Sentry
        $entry = $this->parser->parse($string);
        if (!$entry['stat']) {
            WatchdogReporter::handleLog($level, $entry['message'], $entry['trackId']);
        }
    }

    public function setLogFormat(string $format): void
    {
        $this->innerHandler->setLogFormat($format);
        $this->parser->setFormat($format);
    }

    /**
     * Handler classes really in use, which may differ from the configuration.
     *
     * @return array{
     *     logging_handler: ?string,
     *     inner_logging_handler: ?string,
     *     inner_logging_handler_error: ?string,
     * }
     */
    public static function status(): array
    {
        if (Logger::getLoggingHandler() === null) {
            // SimpleSAMLphp creates the handler with the first message, whatever its level
            Logger::debug('ucowatchdog: checking the logging handler');
        }

        $handler = Logger::getLoggingHandler();
        $active = $handler instanceof self;

        return [
            'logging_handler' => $handler === null ? null : get_debug_type($handler),
            'inner_logging_handler' => $active ? get_debug_type($handler->innerHandler) : null,
            'inner_logging_handler_error' => $active ? null : self::$innerHandlerError,
        ];
    }

    private function createInnerHandler(string $handler, Configuration $config): LoggingHandlerInterface
    {
        $class = self::KNOWN_HANDLERS[strtolower($handler)] ?? $handler;

        if (!class_exists($class)) {
            throw self::invalidHandler($handler, 'unknown handler');
        }
        if (!is_subclass_of($class, LoggingHandlerInterface::class)) {
            throw self::invalidHandler($handler, 'the class does not implement ' . LoggingHandlerInterface::class);
        }
        if (is_a($class, self::class, true)) {
            throw self::invalidHandler($handler, 'WatchdogLoggingHandler cannot delegate to itself');
        }

        return new $class($config);
    }

    private static function invalidHandler(string $handler, string $reason): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf(
            "Invalid value '%s' for the 'inner_logging_handler' option in module_ucowatchdog.php: %s",
            $handler,
            $reason,
        ));
    }
}
