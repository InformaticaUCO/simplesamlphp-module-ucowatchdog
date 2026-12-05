<?php

declare(strict_types=1);

namespace SimpleSAML\Test\Module\ucowatchdog\Logger;

use PHPUnit\Framework\TestCase;
use SimpleSAML\Module\ucowatchdog\Logger\LogLineParser;

final class LogLineParserTest extends TestCase
{
    private const string FORMAT = '%date{M j H:i:s} %process %level %stat[%trackid] %msg';


    public function testExtractsMessageAndTrackIdFromDefaultFormat(): void
    {
        $parser = new LogLineParser();
        $parser->setFormat(self::FORMAT);

        $entry = $parser->parse("%date{M j H:i:s} %process %level [9f8e7d6c5b] Failed to bind LDAP\nsecond line");

        $this->assertSame("Failed to bind LDAP\nsecond line", $entry['message']);
        $this->assertSame('9f8e7d6c5b', $entry['trackId']);
        $this->assertFalse($entry['stat']);
    }


    public function testDetectsStatLinesAndMissingTrackId(): void
    {
        $parser = new LogLineParser();
        $parser->setFormat(self::FORMAT);

        $this->assertTrue($parser->parse('%date{M j H:i:s} %process %level STAT [9f8e7d6c5b] saml20-idp-SSO')['stat']);
        $this->assertNull($parser->parse('%date{M j H:i:s} %process %level [N/A] Early failure')['trackId']);
    }


    public function testSupportsCustomFormatWithSourceIp(): void
    {
        $parser = new LogLineParser();
        $parser->setFormat('%level %srcip (%trackid): %msg');

        $entry = $parser->parse('%level 192.0.2.10 (abcdef1234): Boom');

        $this->assertSame('Boom', $entry['message']);
        $this->assertSame('abcdef1234', $entry['trackId']);
    }


    public function testFallsBackToWholeLineWhenFormatIsUnknownOrUnusable(): void
    {
        $parser = new LogLineParser();
        $this->assertSame('raw line', $parser->parse('raw line')['message']);

        $parser->setFormat('%msg %msg');
        $this->assertSame('a a', $parser->parse('a a')['message']);
    }


    public function testRecognisesSimpleSamlBacktraceLines(): void
    {
        $this->assertTrue(LogLineParser::isBacktraceLine('Backtrace:'));
        $this->assertTrue(LogLineParser::isBacktraceLine('3 /var/simplesamlphp/src/SimpleSAML/Module.php:240 (SimpleSAML\Module::process)'));
        $this->assertTrue(LogLineParser::isBacktraceLine('0 [builtin] (N/A)'));
        $this->assertTrue(LogLineParser::isBacktraceLine('Caused by: RuntimeException: DB down'));
        $this->assertFalse(LogLineParser::isBacktraceLine('SimpleSAML\Error\Exception: Warning - Undefined variable $x at /a.php:3'));
        $this->assertFalse(LogLineParser::isBacktraceLine('3 attempts failed (LDAP)'));
    }
}
