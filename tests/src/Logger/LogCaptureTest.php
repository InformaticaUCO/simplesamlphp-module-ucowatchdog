<?php

declare(strict_types=1);

namespace SimpleSAML\Test\Module\ucowatchdog\Logger;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleSAML\Logger;
use SimpleSAML\Module\ucowatchdog\Logger\LogCapture;

final class LogCaptureTest extends TestCase
{
    private const string FORMAT = '%date{M j H:i:s} %process %level %stat[%trackid] %msg';

    private const string PREFIX = '%date{M j H:i:s} %process %level ';


    private RecordingLogSink $sink;


    protected function setUp(): void
    {
        $this->sink = new RecordingLogSink();
    }


    public function testStatLinesAreIgnoredAndLeaveTheHeldEntryAlone(): void
    {
        $capture = $this->capture(logCaptureLevel: Logger::NOTICE);

        $capture->log(Logger::ERR, self::PREFIX . '[abcdef1234] Boom', self::FORMAT);
        $capture->log(Logger::NOTICE, self::PREFIX . 'STAT [abcdef1234] saml20-idp-SSO', self::FORMAT);
        $this->assertSame([], $this->sink->calls);

        $capture->log(Logger::ERR, self::PREFIX . '[abcdef1234] Backtrace:', self::FORMAT);
        $capture->flush();

        $this->assertSame([
            ['event', Logger::ERR, 'Boom', 'abcdef1234', ['Backtrace:']],
            ['breadcrumb', Logger::ERR, 'Boom'],
        ], $this->sink->calls);
    }


    /**
     * @return array<string, array{string}>
     */
    public static function unusableFormats(): array
    {
        return ['none' => [''], 'without message' => ['%level'], 'repeated message' => ['%msg %msg']];
    }


    #[DataProvider('unusableFormats')]
    public function testWholeLineIsTheMessageWhenTheFormatIsUnusable(string $format): void
    {
        $capture = $this->capture();

        $capture->log(Logger::ERR, '%level [abcdef1234] Boom', $format);
        $capture->flush();

        $this->assertSame(['event', Logger::ERR, '%level [abcdef1234] Boom', null, []], $this->sink->calls[0]);
    }


    public function testBacktraceLinesTravelWithTheHeldEntry(): void
    {
        $capture = $this->capture();
        $backtrace = ['Backtrace:', '0 /index.php:9 (N/A)', 'Caused by: RuntimeException: DB down'];

        $capture->log(Logger::ERR, 'Boom');
        foreach ($backtrace as $line) {
            $capture->log(Logger::ERR, $line);
        }
        $this->assertSame([], $this->sink->calls);

        $capture->log(Logger::INFO, 'Unrelated line');

        $this->assertSame([
            ['event', Logger::ERR, 'Boom', null, $backtrace],
            ['breadcrumb', Logger::ERR, 'Boom'],
            ['breadcrumb', Logger::INFO, 'Unrelated line'],
        ], $this->sink->calls);
    }


    public function testBacktraceIsLimitedTo100Lines(): void
    {
        $capture = $this->capture();

        $capture->log(Logger::ERR, 'Boom');
        for ($i = 1; $i <= 101; $i++) {
            $capture->log(Logger::ERR, $i . ' /a.php:3 (foo)');
        }
        $capture->flush();

        $this->assertCount(2, $this->sink->calls);
        $backtrace = $this->sink->calls[0][4];
        $this->assertIsArray($backtrace);
        $this->assertCount(100, $backtrace);
        $this->assertSame('100 /a.php:3 (foo)', $backtrace[99]);
    }


    public function testBacktraceLinesAreDroppedWhenNothingIsHeld(): void
    {
        $capture = $this->capture();

        $capture->log(Logger::ERR, 'Backtrace:');
        $capture->log(Logger::INFO, '0 /index.php:9 (N/A)');
        $capture->flush();

        $this->assertSame([], $this->sink->calls);
    }


    public function testConsecutiveErrorsAreSentSeparately(): void
    {
        $capture = $this->capture();

        $capture->log(Logger::ERR, 'First');
        $capture->log(Logger::CRIT, 'Second');
        $capture->flush();
        $capture->flush();

        $this->assertSame([
            ['event', Logger::ERR, 'First', null, []],
            ['breadcrumb', Logger::ERR, 'First'],
            ['event', Logger::CRIT, 'Second', null, []],
            ['breadcrumb', Logger::CRIT, 'Second'],
        ], $this->sink->calls);
    }


    public function testOnlyLinesAtOrAboveTheCaptureLevelBecomeEvents(): void
    {
        $capture = $this->capture(logCaptureLevel: Logger::WARNING);

        $capture->log(Logger::WARNING, 'Warning');
        $capture->log(Logger::NOTICE, 'Notice');
        $capture->log(Logger::DEBUG, 'Debug');
        $capture->flush();

        $this->assertSame([
            ['event', Logger::WARNING, 'Warning', null, []],
            ['breadcrumb', Logger::WARNING, 'Warning'],
            ['breadcrumb', Logger::NOTICE, 'Notice'],
        ], $this->sink->calls);
    }


    public function testCapturedDebugLinesProduceNoBreadcrumb(): void
    {
        $capture = $this->capture(logCaptureLevel: Logger::DEBUG);

        $capture->log(Logger::DEBUG, 'Debug');
        $capture->flush();

        $this->assertSame([['event', Logger::DEBUG, 'Debug', null, []]], $this->sink->calls);
    }


    public function testErrorsAfterAnUncaughtExceptionAreOnlyBreadcrumbs(): void
    {
        $capture = $this->capture();

        $capture->log(Logger::ERR, 'Earlier error');
        $capture->markExceptionHandled();
        $this->assertSame([], $this->sink->calls);

        $capture->log(Logger::ERR, 'RuntimeException: Boom');
        $capture->log(Logger::ERR, 'Backtrace:');
        $capture->flush();

        $this->assertSame([
            ['event', Logger::ERR, 'Earlier error', null, []],
            ['breadcrumb', Logger::ERR, 'Earlier error'],
            ['breadcrumb', Logger::ERR, 'RuntimeException: Boom'],
        ], $this->sink->calls);
    }


    public function testErrorsOverTheCapAreOnlyBreadcrumbs(): void
    {
        $capture = $this->capture(maxEvents: 1);

        $capture->log(Logger::ERR, 'One');
        $capture->log(Logger::ERR, 'Two');
        $capture->flush();

        $this->assertSame([
            ['event', Logger::ERR, 'One', null, []],
            ['breadcrumb', Logger::ERR, 'One'],
            ['breadcrumb', Logger::ERR, 'Two'],
        ], $this->sink->calls);
    }


    public function testTellsWhetherAnEntryIsHeld(): void
    {
        $capture = $this->capture();

        $capture->log(Logger::INFO, 'Info');
        $this->assertFalse($capture->hasHeldEntry());
        $capture->log(Logger::ERR, 'Boom');
        $this->assertTrue($capture->hasHeldEntry());
        $capture->flush();
        $this->assertFalse($capture->hasHeldEntry());
    }


    private function capture(int $logCaptureLevel = Logger::ERR, int $maxEvents = 5): LogCapture
    {
        return new LogCapture($this->sink, $logCaptureLevel, $maxEvents);
    }
}
