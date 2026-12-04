<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use stdClass;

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

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function sendDefaultPiiValues(): array
    {
        return [
            'true' => [true, true],
            'integer 1' => [1, true],
            "'1'" => ['1', true],
            "'true'" => ['true', true],
            "'yes'" => ['yes', true],
            "'on'" => ['on', true],
            'false' => [false, false],
            'integer 0' => [0, false],
            "'0'" => ['0', false],
            "'false'" => ['false', false],
            "'no'" => ['no', false],
            "'off'" => ['off', false],
            'empty string' => ['', false],
            'null' => [null, false],
            'unrecognised string' => ['disabled', false],
            'unrecognised integer' => [2, false],
            'array' => [['true'], false],
            'object' => [new stdClass(), false],
        ];
    }

    #[DataProvider('sendDefaultPiiValues')]
    public function testSendDefaultPiiIsOnlyEnabledByARecognisedValue(mixed $value, bool $expected): void
    {
        $this->assertSame($expected, WatchdogConfig::fromArray(['send_default_pii' => $value])->sendDefaultPii);
    }

    /**
     * @return iterable<string, array{string, string, mixed, int}>
     */
    public static function integerValues(): iterable
    {
        $options = [
            // option => [property, default, result for -1]
            'log_capture_level' => ['logCaptureLevel', 3, -1],
            'max_log_events_per_request' => ['maxLogEventsPerRequest', 5, 0],
            'breaker_ttl' => ['breakerTtl', 60, 0],
        ];

        foreach ($options as $option => [$property, $default, $negative]) {
            $values = [
                'integer' => [7, 7],
                'integer string' => ['7', 7],
                'zero' => [0, 0],
                'zero string' => ['0', 0],
                'negative' => [-1, $negative],
                'negative string' => ['-1', $negative],
                'non-numeric string' => ['many', $default],
                'empty string' => ['', $default],
                'decimal string' => ['2.5', $default],
                'float' => [2.0, $default],
                'true' => [true, $default],
                'false' => [false, $default],
                'null' => [null, $default],
                'array' => [[7], $default],
                'object' => [new stdClass(), $default],
            ];
            foreach ($values as $name => [$value, $expected]) {
                yield "$option: $name" => [$option, $property, $value, $expected];
            }
        }
    }

    #[DataProvider('integerValues')]
    public function testIntegerOptions(string $option, string $property, mixed $value, int $expected): void
    {
        $this->assertSame($expected, WatchdogConfig::fromArray([$option => $value])->{$property});
    }

    /**
     * @return iterable<string, array{string, string, mixed, float}>
     */
    public static function floatValues(): iterable
    {
        $options = [
            'http_timeout' => ['httpTimeout', 2.0],
            'http_connect_timeout' => ['httpConnectTimeout', 1.0],
        ];

        foreach ($options as $option => [$property, $default]) {
            yield "$option: integer" => [$option, $property, 9, 9.0];
            yield "$option: integer string" => [$option, $property, '9', 9.0];
            yield "$option: decimal string" => [$option, $property, '0.5', 0.5];
            yield "$option: non-numeric string" => [$option, $property, 'slow', $default];
            yield "$option: true" => [$option, $property, true, $default];
            yield "$option: null" => [$option, $property, null, $default];
            yield "$option: array" => [$option, $property, [9], $default];
        }
    }

    #[DataProvider('floatValues')]
    public function testFloatOptions(string $option, string $property, mixed $value, float $expected): void
    {
        $this->assertSame($expected, WatchdogConfig::fromArray([$option => $value])->{$property});
    }

    public function testIgnoresTheRemovedTracesSampleRateOption(): void
    {
        $this->assertEquals(
            WatchdogConfig::fromArray(['dsn' => 'https://key@glitchtip.example.org/1']),
            WatchdogConfig::fromArray(['dsn' => 'https://key@glitchtip.example.org/1', 'traces_sample_rate' => 0.25]),
        );
    }
}
