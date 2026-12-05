<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use SimpleSAML\Configuration;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;

final class WatchdogConfigLoadTest extends WatchdogTestCase
{
    private const string DSN = 'https://key@glitchtip.example.org/1';

    private const array VARIABLES = [
        'SENTRY_DSN',
        'SENTRY_ENVIRONMENT',
        'SENTRY_RELEASE',
        'SENTRY_IGNORED_ERROR_CODES',
    ];


    /** @var array<string, string|false> */
    private array $environment = [];

    private string $configDir;


    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::VARIABLES as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }

        // Empty, so that no module_ucowatchdog.php is found unless the test writes one
        $this->configDir = sys_get_temp_dir() . '/ucowatchdog-test-' . bin2hex(random_bytes(6));
        mkdir($this->configDir);
        Configuration::setConfigDir($this->configDir);
    }


    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        array_map('unlink', glob($this->configDir . '/*') ?: []);
        rmdir($this->configDir);
    }


    public function testWithoutAConfigFileReadsTheEnvironment(): void
    {
        putenv('SENTRY_DSN=' . self::DSN);
        putenv('SENTRY_ENVIRONMENT=staging');
        putenv('SENTRY_RELEASE=idp@2.5.0');
        putenv('SENTRY_IGNORED_ERROR_CODES= nostate, custom_noise ,,');

        $config = WatchdogConfig::load();

        $this->assertSame(self::DSN, $config->dsn);
        $this->assertSame('staging', $config->environment);
        $this->assertSame('idp@2.5.0', $config->release);
        $this->assertSame(['NOSTATE', 'CUSTOM_NOISE'], $config->ignoredErrorCodes);
    }


    public function testWithoutAConfigFileOrEnvironmentIsDisabledWithTheDefaults(): void
    {
        putenv('SENTRY_IGNORED_ERROR_CODES= ');

        $config = WatchdogConfig::load();

        $this->assertFalse($config->isEnabled());
        $this->assertSame('production', $config->environment);
        $this->assertNull($config->release);
        $this->assertSame(WatchdogConfig::DEFAULT_IGNORED_ERROR_CODES, $config->ignoredErrorCodes);
    }


    public function testAnEmptyConfigFileReadsTheEnvironment(): void
    {
        putenv('SENTRY_DSN=' . self::DSN);
        $this->useModuleConfig([]);

        $this->assertSame(self::DSN, WatchdogConfig::load()->dsn);
    }


    public function testAConfigFileThatFailsToLoadReadsTheEnvironment(): void
    {
        putenv('SENTRY_DSN=' . self::DSN);
        file_put_contents(
            $this->configDir . '/module_ucowatchdog.php',
            "<?php\n\nthrow new RuntimeException('broken configuration file');\n",
        );

        $this->assertSame(self::DSN, WatchdogConfig::load()->dsn);
    }


    public function testTheConfigFileWinsOverTheEnvironment(): void
    {
        putenv('SENTRY_DSN=' . self::DSN);
        putenv('SENTRY_ENVIRONMENT=staging');
        $this->useModuleConfig(['environment' => 'development']);

        $config = WatchdogConfig::load();

        $this->assertSame('', $config->dsn);
        $this->assertSame('development', $config->environment);
    }


    public function testOptionsNoLongerReadStillLoad(): void
    {
        $this->useModuleConfig(['dsn' => self::DSN, 'breaker_ttl' => 60, 'breaker_dir' => '/var/cache/idp']);

        $this->assertSame(self::DSN, WatchdogConfig::load()->dsn);
    }


    /**
     * @param array<string, mixed> $options
     */
    private function useModuleConfig(array $options): void
    {
        Configuration::setPreLoadedConfig(Configuration::loadFromArray($options), 'module_ucowatchdog.php');
    }
}
