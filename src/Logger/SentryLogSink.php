<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog\Logger;

use Sentry\Breadcrumb;
use Sentry\Severity;
use Sentry\State\Scope;
use SimpleSAML\Logger;
use Throwable;

use function Sentry\addBreadcrumb;
use function Sentry\captureMessage;
use function Sentry\withScope;

final class SentryLogSink implements LogSink
{
    public function sendEvent(int $level, string $message, ?string $trackId, array $backtrace): void
    {
        try {
            withScope(static function (Scope $scope) use ($level, $message, $trackId, $backtrace): void {
                $scope->setTag('source', 'logger');
                if ($trackId !== null) {
                    $scope->setTag('track_id', $trackId);
                }
                if ($backtrace !== []) {
                    $scope->setContext('log', ['backtrace' => $backtrace]);
                }
                captureMessage($message, self::mapSeverity($level));
            });
        } catch (Throwable) {
            // Never disrupt logging
        }
    }


    public function addBreadcrumb(int $level, string $message): void
    {
        try {
            addBreadcrumb(new Breadcrumb(
                self::mapBreadcrumbLevel($level),
                Breadcrumb::TYPE_DEFAULT,
                'simplesamlphp',
                $message,
            ));
        } catch (Throwable) {
            // Never disrupt logging
        }
    }


    private static function mapSeverity(int $level): Severity
    {
        return match (true) {
            $level <= Logger::CRIT => Severity::fatal(),
            $level === Logger::ERR => Severity::error(),
            $level === Logger::WARNING => Severity::warning(),
            $level === Logger::NOTICE, $level === Logger::INFO => Severity::info(),
            default => Severity::debug(),
        };
    }


    private static function mapBreadcrumbLevel(int $level): string
    {
        return match (true) {
            $level <= Logger::CRIT => Breadcrumb::LEVEL_FATAL,
            $level === Logger::ERR => Breadcrumb::LEVEL_ERROR,
            $level === Logger::WARNING => Breadcrumb::LEVEL_WARNING,
            $level === Logger::NOTICE, $level === Logger::INFO => Breadcrumb::LEVEL_INFO,
            default => Breadcrumb::LEVEL_DEBUG,
        };
    }
}
