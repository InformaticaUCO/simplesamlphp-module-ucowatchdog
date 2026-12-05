<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog\Logger;

use SimpleSAML\Logger;

/**
 * Recovers the raw message and track ID from the line SimpleSAML\Logger hands
 * to a logging handler: `logging.format` with only %trackid, %msg, %srcip and
 * %stat substituted (%date, %process and %level are still literal placeholders).
 */
final class LogLineParser
{
    private ?string $pattern = null;


    public function setFormat(string $format): void
    {
        $this->pattern = null;

        if (
            substr_count($format, '%msg') !== 1
            || substr_count($format, '%trackid') > 1
            || substr_count($format, '%stat') > 1
        ) {
            return;
        }

        $this->pattern = '/^' . strtr(preg_quote($format, '/'), [
            '%trackid' => '(?<trackid>\S*)',
            '%msg' => '(?<msg>.*)',
            '%srcip' => '\S*',
            '%stat' => '(?<stat>(?:STAT )?)',
        ]) . '$/s';
    }


    /**
     * @return array{message: string, trackId: ?string, stat: bool}
     */
    public function parse(string $line): array
    {
        if ($this->pattern !== null && preg_match($this->pattern, $line, $m) === 1) {
            $trackId = $m['trackid'] ?? '';

            return [
                'message' => $m['msg'],
                'trackId' => in_array($trackId, ['', 'N/A', Logger::NO_TRACKID], true) ? null : $trackId,
                'stat' => ($m['stat'] ?? '') !== '',
            ];
        }

        return [
            'message' => $line,
            'trackId' => null,
            'stat' => str_contains($line, ' STAT ['),
        ];
    }


    /**
     * Whether a message is one of the continuation lines emitted by
     * SimpleSAML\Error\Exception::logBacktrace().
     */
    public static function isBacktraceLine(string $message): bool
    {
        return $message === 'Backtrace:'
            || str_starts_with($message, 'Caused by: ')
            || preg_match('/^\d+ (?:.+:\d+|\[builtin\]) \(.+\)$/', $message) === 1;
    }
}
