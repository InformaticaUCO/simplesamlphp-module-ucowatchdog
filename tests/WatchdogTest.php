<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\SentrySdk;
use SimpleSAML\Configuration;
use SimpleSAML\Logger;
use SimpleSAML\Logger\FileLoggingHandler;
use SimpleSAML\Module\ucowatchdog\Logger\WatchdogLoggingHandler;
use SimpleSAML\Module\ucowatchdog\Watchdog;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;
use SimpleSAML\Session;

require_once __DIR__ . '/../hooks/hook_exception_handler.php';

final class WatchdogTest extends TestCase
{
    private const LOADS = 'ucowatchdog_test_config_loads';

    private string|false $dsn;

    private string $configDir;

    protected function setUp(): void
    {
        $this->dsn = getenv('SENTRY_DSN');
        putenv('SENTRY_DSN');

        $this->configDir = sys_get_temp_dir() . '/ucowatchdog-test-' . bin2hex(random_bytes(6));
        mkdir($this->configDir);
        Configuration::setConfigDir($this->configDir);
        Configuration::setPreLoadedConfig(Configuration::loadFromArray([
            'logging.handler' => WatchdogLoggingHandler::class,
            'loggingdir' => $this->configDir . '/',
        ], '[ARRAY]', 'simplesaml'), 'config.php');
        Logger::setLoggingHandler(null);
        // SimpleSAMLphp reads it when it creates the session
        $_SERVER['REQUEST_URI'] = '/';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REQUEST_URI']);
        Session::clearInternalState();
        Watchdog::reset();
        // Shutdown functions of the reporters built here must find no client
        SentrySdk::init();
        Logger::setLoggingHandler(null);
        Configuration::clearInternalState();
        putenv($this->dsn === false ? 'SENTRY_DSN' : 'SENTRY_DSN=' . $this->dsn);
        unset($GLOBALS[self::LOADS]);
        array_map('unlink', glob($this->configDir . '/*') ?: []);
        rmdir($this->configDir);
    }

    public function testBuildsOneReporterFromTheLoadedConfiguration(): void
    {
        Configuration::setPreLoadedConfig(
            Configuration::loadFromArray(['environment' => 'staging']),
            'module_ucowatchdog.php',
        );

        $reporter = Watchdog::reporter();

        $this->assertSame('staging', $reporter->getConfig()->environment);
        $this->assertSame($reporter, Watchdog::reporter());
    }

    public function testLineLoggedWhileLoadingTheConfigurationDoesNotStartOver(): void
    {
        file_put_contents($this->configDir . '/module_ucowatchdog.php', sprintf(
            <<<'PHP'
            <?php

            $GLOBALS['%1$s'] = ($GLOBALS['%1$s'] ?? 0) + 1;
            if ($GLOBALS['%1$s'] === 1) {
                // Makes SimpleSAMLphp build the logging handler, which asks for the reporter
                \SimpleSAML\Logger::warning('logged while loading the configuration');
            }

            $config = ['environment' => 'staging', 'inner_logging_handler' => 'stderr'];
            PHP,
            self::LOADS,
        ));

        $reporter = Watchdog::reporter();

        $this->assertSame(1, $GLOBALS[self::LOADS]);
        $this->assertSame('staging', $reporter->getConfig()->environment);
        $this->assertSame($reporter, Watchdog::reporter());
        // Built before the configuration was known, as when the reporter was static
        $this->assertSame(FileLoggingHandler::class, WatchdogLoggingHandler::status()['inner_logging_handler']);
    }

    public function testExceptionHookReportsThroughTheReporterInUse(): void
    {
        $transport = new RecordingTransport();
        Watchdog::install(new WatchdogReporter(
            new WatchdogConfig(dsn: 'https://key@glitchtip.example.org/1', breakerTtl: 0),
            $transport,
        ));
        $exception = new RuntimeException('Boom');

        ucowatchdog_hook_exception_handler($exception);

        $this->assertCount(1, $transport->events);
        $this->assertSame('exception_handler', $transport->events[0]->getTags()['source']);
    }
}
