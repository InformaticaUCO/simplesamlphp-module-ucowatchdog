<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog\Logger;

use SimpleSAML\Configuration;
use SimpleSAML\Logger\ErrorLogLoggingHandler;
use SimpleSAML\Logger\FileLoggingHandler;
use SimpleSAML\Logger\LoggingHandlerInterface;
use SimpleSAML\Logger\StandardErrorLoggingHandler;
use SimpleSAML\Logger\SyslogLoggingHandler;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;

/**
 * SimpleSAMLphp LoggingHandlerInterface decorator that preserves normal logging
 * (FileLoggingHandler by default) while initializing GlitchTip/Sentry early,
 * recording breadcrumbs, and forwarding error/critical log messages.
 */
class WatchdogLoggingHandler implements LoggingHandlerInterface
{
    private LoggingHandlerInterface $innerHandler;

    private LogLineParser $parser;

    public function __construct(Configuration $config, ?LoggingHandlerInterface $innerHandler = null)
    {
        $this->parser = new LogLineParser();

        WatchdogReporter::init();

        if ($innerHandler !== null) {
            $this->innerHandler = $innerHandler;
            return;
        }

        $innerName = WatchdogReporter::getConfig()->innerLoggingHandler;
        $this->innerHandler = $this->createInnerHandler($innerName, $config);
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

    private function createInnerHandler(string $handler, Configuration $config): LoggingHandlerInterface
    {
        $knownHandlers = [
            'syslog' => SyslogLoggingHandler::class,
            'file' => FileLoggingHandler::class,
            'errorlog' => ErrorLogLoggingHandler::class,
            'stderr' => StandardErrorLoggingHandler::class,
        ];

        $lower = strtolower($handler);
        if (array_key_exists($lower, $knownHandlers)) {
            $class = $knownHandlers[$lower];
            return new $class($config);
        }

        if (class_exists($handler) && in_array(LoggingHandlerInterface::class, class_implements($handler) ?: [], true)) {
            /** @var LoggingHandlerInterface $instance */
            $instance = new $handler($config);
            return $instance;
        }

        return new FileLoggingHandler($config);
    }
}
