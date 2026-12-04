<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;

final class WatchdogConfigTest extends TestCase
{
    public function testDefaultsWhenEmpty(): void
    {
        $config = WatchdogConfig::fromArray([]);

        $this->assertFalse($config->isEnabled());
        $this->assertSame('', $config->dsn);
        $this->assertSame('production', $config->environment);
        $this->assertNull($config->release);
        $this->assertFalse($config->sendDefaultPii);
        $this->assertSame(2.0, $config->httpTimeout);
        $this->assertSame(1.0, $config->httpConnectTimeout);
        $this->assertSame(60, $config->breakerTtl);
        $this->assertNull($config->breakerDir);
        $this->assertSame('file', $config->innerLoggingHandler);
        $this->assertSame(3, $config->logCaptureLevel);
        $this->assertSame(5, $config->maxLogEventsPerRequest);
        $this->assertSame(WatchdogConfig::DEFAULT_IGNORED_ERROR_CODES, $config->ignoredErrorCodes);
    }

    public function testFromArrayParsesCustomValues(): void
    {
        $config = WatchdogConfig::fromArray([
            'dsn' => '  https://key@glitchtip.example.org/1  ',
            'environment' => 'staging',
            'release' => 'idp@2.5.0',
            'send_default_pii' => true,
            'http_timeout' => 5.0,
            'http_connect_timeout' => 1.5,
            'inner_logging_handler' => 'syslog',
            'log_capture_level' => 2,
            'breaker_ttl' => 120,
            'breaker_dir' => ' /var/cache/idp ',
            'ignored_error_codes' => ['nostate', ' custom_noise ', ''],
            'ignored_exceptions' => ['\\RuntimeException', ''],
        ]);

        $this->assertTrue($config->isEnabled());
        $this->assertSame('https://key@glitchtip.example.org/1', $config->dsn);
        $this->assertSame('staging', $config->environment);
        $this->assertSame('idp@2.5.0', $config->release);
        $this->assertTrue($config->sendDefaultPii);
        $this->assertSame(5.0, $config->httpTimeout);
        $this->assertSame(1.5, $config->httpConnectTimeout);
        $this->assertSame('syslog', $config->innerLoggingHandler);
        $this->assertSame(2, $config->logCaptureLevel);
        $this->assertSame(120, $config->breakerTtl);
        $this->assertSame('/var/cache/idp', $config->breakerDir);
        $this->assertSame(['NOSTATE', 'CUSTOM_NOISE'], $config->ignoredErrorCodes);
        $this->assertSame(['RuntimeException'], $config->ignoredExceptions);
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function innerLoggingHandlerValues(): array
    {
        return [
            'null is unset' => [null, 'file'],
            'empty is not unset' => [' ', ''],
            'not a string' => [false, 'false'],
            'array' => [['syslog'], '["syslog"]'],
        ];
    }

    #[DataProvider('innerLoggingHandlerValues')]
    public function testInnerLoggingHandlerOnlyDefaultsWhenUnset(mixed $value, string $expected): void
    {
        $config = WatchdogConfig::fromArray(['inner_logging_handler' => $value]);

        $this->assertSame($expected, $config->innerLoggingHandler);
    }

    public function testIgnoresTheRemovedTracesSampleRateOption(): void
    {
        $this->assertEquals(
            WatchdogConfig::fromArray(['dsn' => 'https://key@glitchtip.example.org/1']),
            WatchdogConfig::fromArray(['dsn' => 'https://key@glitchtip.example.org/1', 'traces_sample_rate' => 0.25]),
        );
    }
}
