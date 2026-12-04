<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use InvalidArgumentException;
use Locale;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\SentrySdk;
use SimpleSAML\Configuration;
use SimpleSAML\Locale\Translate;
use SimpleSAML\Logger;
use SimpleSAML\Logger\ErrorLogLoggingHandler;
use SimpleSAML\Module\admin\Controller\Menu;
use SimpleSAML\Module\ucowatchdog\Controller\DiagnosticsController;
use SimpleSAML\Module\ucowatchdog\Logger\WatchdogLoggingHandler;
use SimpleSAML\Module\ucowatchdog\Watchdog;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;
use SimpleSAML\Session;
use SimpleSAML\Utils;
use SimpleSAML\XHTML\Template;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

require_once __DIR__ . '/../hooks/hook_configpage.php';

final class DiagnosticsControllerTest extends TestCase
{
    private const DSN = 'https://public@glitchtip.example.org/1';

    private const MODULE_DIRS = ['templates', 'locales', 'public'];

    private Configuration $config;

    private string $defaultLocale;

    private ?string $breakerDir = null;

    private WatchdogReporter $reporter;

    /**
     * SimpleSAMLphp only resolves templates, catalogues and assets below its own modules directory.
     */
    public static function setUpBeforeClass(): void
    {
        $moduleDir = self::moduleDir();
        if (!is_dir($moduleDir)) {
            mkdir($moduleDir);
        }
        foreach (self::MODULE_DIRS as $dir) {
            if (!file_exists($moduleDir . '/' . $dir)) {
                symlink(dirname(__DIR__) . '/' . $dir, $moduleDir . '/' . $dir);
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        $moduleDir = self::moduleDir();
        foreach (self::MODULE_DIRS as $dir) {
            if (is_link($moduleDir . '/' . $dir)) {
                unlink($moduleDir . '/' . $dir);
            }
        }
        if (is_dir($moduleDir)) {
            rmdir($moduleDir);
        }
    }

    protected function setUp(): void
    {
        // The available languages are checked against the ICU data of the process locale
        $this->defaultLocale = Locale::getDefault();
        Locale::setDefault('en');

        // SimpleSAMLphp reads it when it creates the session
        $_SERVER['REQUEST_URI'] = '/';

        $this->useLanguage('en');
        $this->useReporter(new WatchdogReporter(new WatchdogConfig()));
        Logger::setLogLevel(Logger::INFO);
        Logger::setLoggingHandler(
            new WatchdogLoggingHandler($this->config, new CustomLoggingHandler($this->config)),
        );
    }

    protected function tearDown(): void
    {
        Watchdog::reset();
        // Shutdown functions of the reporters built here must find no client
        SentrySdk::init();
        Logger::setLoggingHandler(null);
        Session::clearInternalState();
        unset($_SERVER['REQUEST_URI']);
        Configuration::clearInternalState();
        Locale::setDefault($this->defaultLocale);

        if ($this->breakerDir !== null) {
            chmod($this->breakerDir, 0755);
            array_map('unlink', glob($this->breakerDir . '/*') ?: []);
            rmdir($this->breakerDir);
            $this->breakerDir = null;
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function reportingStates(): array
    {
        return [
            'disabled' => ['', '<strong class="ucowatchdog-ko">Disabled</strong> (set <code>SENTRY_DSN</code>'],
            'enabled' => [self::DSN, '<strong class="ucowatchdog-ok">Enabled</strong> (DSN configured and SDK loaded)'],
            'failed, with the reason escaped' => [
                'not-a-dsn',
                '<strong class="ucowatchdog-ko">Initialization failed</strong>: The &quot;&lt;dsn&gt;&quot; DSN must',
            ],
        ];
    }

    #[DataProvider('reportingStates')]
    public function testShowsTheReportingState(string $dsn, string $expected): void
    {
        $this->useReporter(new WatchdogReporter(new WatchdogConfig(dsn: $dsn)));

        $this->assertStringContainsString($expected, $this->html($this->controller()->index(new Request())));
    }

    public function testFormatParameterIsIgnored(): void
    {
        $controller = $this->controller();

        $this->assertSame(
            $this->html($controller->index(new Request())),
            $this->html($controller->index(new Request(['format' => 'json']))),
        );
    }

    public function testShowsTheInnerHandlerInUseInsteadOfTheConfiguredOne(): void
    {
        $this->useReporter(new WatchdogReporter(new WatchdogConfig(innerLoggingHandler: 'syslog')));

        $html = $this->html($this->controller()->index(new Request()));

        $this->assertStringContainsString('<code>' . WatchdogLoggingHandler::class . '</code>', $html);
        $this->assertStringContainsString('<code>' . CustomLoggingHandler::class . '</code>', $html);
        $this->assertStringNotContainsString('Not usable', $html);
        $this->assertStringNotContainsString('Not in use', $html);
    }

    public function testShowsWhyTheInnerHandlerWasRejected(): void
    {
        $this->useReporter(new WatchdogReporter(new WatchdogConfig(innerLoggingHandler: 'sylog')));
        try {
            new WatchdogLoggingHandler($this->config);
            $this->fail('The inner handler was accepted');
        } catch (InvalidArgumentException) {
            Logger::setLoggingHandler(new ErrorLogLoggingHandler($this->config));
        }

        $html = $this->html($this->controller()->index(new Request()));

        $this->assertStringContainsString('<code>' . ErrorLogLoggingHandler::class . '</code>', $html);
        $this->assertMatchesRegularExpression('#Not usable</strong>: .*&\#039;sylog&\#039;#', $html);
    }

    public function testShowsThatTheWatchdogHandlerIsNotInUse(): void
    {
        Logger::setLoggingHandler(new ErrorLogLoggingHandler($this->config));

        $html = $this->html($this->controller()->index(new Request()));

        $this->assertStringContainsString('<code>' . ErrorLogLoggingHandler::class . '</code>', $html);
        $this->assertStringContainsString('Not in use</strong>', $html);
    }

    public function testEveryFormCarriesTheSessionToken(): void
    {
        $this->initReporter(breakerOpen: true);

        $html = $this->html($this->controller()->index(new Request()));

        $this->assertSame(5, substr_count($html, '<form method="post"'));
        $this->assertSame(5, substr_count($html, 'name="csrf_token" value="' . $this->tokenFrom($html) . '"'));
    }

    public function testTokenIsStableWithinASessionAndUnpredictable(): void
    {
        $first = $this->tokenFrom($this->html($this->controller()->index(new Request())));
        $second = $this->tokenFrom($this->html($this->controller()->index(new Request())));

        Session::clearInternalState();
        $other = $this->tokenFrom($this->html($this->controller()->index(new Request())));

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
        $this->assertSame($first, $second);
        $this->assertNotSame($first, $other);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function rejectedTokens(): array
    {
        return [
            'missing' => [[]],
            'empty' => [['csrf_token' => '']],
            'wrong' => [['csrf_token' => str_repeat('0', 64)]],
            'not a string' => [['csrf_token' => ['a']]],
        ];
    }

    /**
     * @param array<string, mixed> $token
     */
    #[DataProvider('rejectedTokens')]
    public function testTriggerWithoutValidTokenIsRejectedAndSendsNothing(array $token): void
    {
        $transport = $this->initReporter();
        $controller = $this->controller();
        $controller->index(new Request());

        foreach (['log', 'exception', 'saml', 'ignored', 'reset'] as $type) {
            $response = $controller->trigger($this->post(['type' => $type] + $token));

            $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), $type);
            $this->assertStringContainsString('class="message-box error"', $this->html($response), $type);
        }

        $this->reporter->finishRequest();
        $this->assertSame([], $transport->events);
    }

    public function testResetWithoutValidTokenLeavesTheBreakerOpen(): void
    {
        $this->initReporter(breakerOpen: true);

        $this->controller()->trigger($this->post(['type' => 'reset']));

        $this->assertTrue($this->reporter->isBreakerOpen());
    }

    public function testTriggerWithValidTokenSendsTheLogEvent(): void
    {
        $transport = $this->initReporter();
        $controller = $this->controller();
        $token = $this->tokenFrom($this->html($controller->index(new Request())));

        $response = $controller->trigger($this->post(['type' => 'log', 'csrf_token' => $token]));
        $this->reporter->finishRequest();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertStringContainsString('class="message-box success"', $this->html($response));
        $this->assertCount(1, $transport->events);
    }

    public function testTriggerWithValidTokenThrowsTheRequestedException(): void
    {
        $controller = $this->controller();
        $token = $this->tokenFrom($this->html($controller->index(new Request())));

        $this->expectException(RuntimeException::class);

        $controller->trigger($this->post(['type' => 'exception', 'csrf_token' => $token]));
    }

    public function testResetWithValidTokenClosesTheBreaker(): void
    {
        $this->initReporter(breakerOpen: true);
        $controller = $this->controller();
        $token = $this->tokenFrom($this->html($controller->index(new Request())));

        $html = $this->html($controller->trigger($this->post(['type' => 'reset', 'csrf_token' => $token])));

        $this->assertStringContainsString(
            '<div class="message-box success">Circuit breaker reset. The next event will be sent.</div>',
            $html,
        );
        $this->assertStringContainsString('<strong class="ucowatchdog-ok">Closed</strong>', $html);
        $this->assertFalse($this->reporter->isBreakerOpen());
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function failedResetMessages(): array
    {
        return [
            'English' => [
                'en',
                'The circuit breaker could not be reset: the marker file in %s cannot be deleted.',
                'Pause not working properly',
            ],
            'Spanish' => [
                'es',
                'No se ha podido restablecer el «circuit breaker»: no se puede borrar el fichero de estado de %s.',
                'La pausa no funciona correctamente',
            ],
        ];
    }

    #[DataProvider('failedResetMessages')]
    public function testResetThatCannotDeleteTheMarkerIsAnError(string $language, string $message, string $row): void
    {
        $this->useLanguage($language);
        $this->initReporter(breakerOpen: true, dirSuffix: '<b>');
        chmod((string) $this->breakerDir, 0555);
        if (is_writable((string) $this->breakerDir)) {
            $this->markTestSkipped('Directory permissions do not apply to root');
        }
        $controller = $this->controller();
        $token = $this->tokenFrom($this->html($controller->index(new Request())));

        $html = $this->html($controller->trigger($this->post(['type' => 'reset', 'csrf_token' => $token])));

        $this->assertStringContainsString(
            '<div class="message-box error">'
                . sprintf($message, htmlspecialchars((string) $this->breakerDir)) . '</div>',
            $html,
        );
        $this->assertStringNotContainsString('message-box success', $html);
        $this->assertStringContainsString($row, $html);
        $this->assertStringContainsString('value="reset"', $html);
    }

    /**
     * @return array<string, array{string, ?string, string}>
     */
    public static function unusableBreakerDirectories(): array
    {
        return [
            'escaped directory' => [
                'en',
                __FILE__ . '/<b>cache</b>',
                'Pause not working properly</strong> (the directory '
                    . __FILE__ . '/&lt;b&gt;cache&lt;/b&gt;, or the marker file in it, is not writable;',
            ],
            'none' => [
                'en',
                null,
                'Pause not working properly</strong> '
                    . '(neither <code>breaker_dir</code> nor <code>cachedir</code> is set;',
            ],
            'directory, in Spanish' => [
                'es',
                __FILE__ . '/cache',
                'La pausa no funciona correctamente</strong> (no se puede escribir en el directorio '
                    . __FILE__ . '/cache o en su fichero de estado;',
            ],
            'none, in Spanish' => [
                'es',
                null,
                'La pausa no funciona correctamente</strong> '
                    . '(no se ha definido ni <code>breaker_dir</code> ni <code>cachedir</code>;',
            ],
        ];
    }

    #[DataProvider('unusableBreakerDirectories')]
    public function testShowsThatThePauseCannotBeShared(string $language, ?string $dir, string $expected): void
    {
        $this->useLanguage($language);
        $this->useReporter(new WatchdogReporter(new WatchdogConfig(dsn: self::DSN, breakerDir: $dir)));

        $html = $this->html($this->controller()->index(new Request()));

        $this->assertStringContainsString('<strong class="ucowatchdog-ko">' . $expected, $html);
        $this->assertStringNotContainsString('>Closed<', $html);
        $this->assertStringNotContainsString('>Cerrado<', $html);
    }

    public function testOpenBreakerWhoseMarkerCannotBeWrittenKeepsTheResetButton(): void
    {
        if (!is_file('/etc/passwd') || is_writable('/etc/passwd')) {
            $this->markTestSkipped('Needs a file that this user cannot touch');
        }
        $this->initReporter(breakerOpen: true);
        $marker = (glob($this->breakerDir . '/*') ?: [])[0];
        unlink($marker);
        symlink('/etc/passwd', $marker);
        $this->useReporter(new WatchdogReporter(
            new WatchdogConfig(dsn: self::DSN, breakerTtl: PHP_INT_MAX, breakerDir: $this->breakerDir),
        ));

        $html = $this->html($this->controller()->index(new Request()));

        $this->assertStringContainsString('>Open</strong>', $html);
        $this->assertStringContainsString('value="reset"', $html);
        $this->assertStringContainsString('Pause not working properly', $html);
    }

    public function testShowsNothingNewWhenThePauseCanBeSharedOrIsNotMeantToBe(): void
    {
        $configs = [
            new WatchdogConfig(dsn: self::DSN, breakerDir: sys_get_temp_dir()),
            new WatchdogConfig(dsn: self::DSN, breakerTtl: 0),
            new WatchdogConfig(),
            new WatchdogConfig(dsn: 'not-a-dsn'),
        ];

        foreach ($configs as $config) {
            $this->useReporter(new WatchdogReporter($config));
            $html = $this->html($this->controller()->index(new Request()));

            $this->assertStringContainsString('<strong class="ucowatchdog-ok">Closed</strong>', $html);
            $this->assertStringNotContainsString('Pause not working properly', $html);
        }
    }

    public function testPageHasNoInlineStylesOrScripts(): void
    {
        $this->initReporter(breakerOpen: true);
        $controller = $this->controller();

        $pages = [
            $this->html($controller->index(new Request())),
            $this->html($controller->trigger($this->post(['type' => 'log']))),
        ];

        foreach ($pages as $html) {
            $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=|<style\b|\son[a-z]+\s*=/i', $html);
            $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)/i', $html);
            $this->assertMatchesRegularExpression(
                '#<link rel="stylesheet" href="[^"]*ucowatchdog/assets/css/diagnostics\.css\?tag=[0-9a-f]+">#',
                $html,
            );
        }
    }

    public function testTemplateSourceHasNoInlineStyles(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../templates/diagnostics.twig');

        $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=|<style\b|<script\b/i', $source);
    }

    public function testPageIsRenderedInSpanish(): void
    {
        $this->useLanguage('es');
        $this->initReporter(breakerOpen: true);
        $controller = $this->controller();

        $html = $this->html($controller->index(new Request()));
        $rejected = $this->html($controller->trigger($this->post(['type' => 'log'])));
        $accepted = $this->html(
            $controller->trigger($this->post(['type' => 'log', 'csrf_token' => $this->tokenFrom($html)])),
        );

        $this->assertStringContainsString('<title>Diagnóstico del envío de errores de Watchdog</title>', $html);
        $this->assertStringContainsString('<h2>Diagnóstico del envío de errores de Watchdog</h2>', $html);
        $this->assertStringContainsString('envío en pausa durante 60 s como máximo', $html);
        $this->assertStringContainsString('Restablecer', $html);
        $this->assertStringContainsString('<code>saml.sp_entity_id</code> y <code>track_id</code>', $html);
        $this->assertStringNotContainsString('&lt;', $html);
        $this->assertStringContainsString('La petición no es válida', $rejected);
        $this->assertStringContainsString('Se ha registrado un error de prueba', $accepted);
    }

    public function testEveryEnglishMessageHasASpanishTranslation(): void
    {
        $english = $this->catalogue('en');
        $spanish = $this->catalogue('es');

        $this->assertNotSame([], $english);
        $this->assertSame(array_keys($english), array_keys($spanish));
        $this->assertNotContains('', $spanish);
    }

    public function testEveryTemplateMessageIsInTheCatalogue(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../templates/diagnostics.twig');
        preg_match_all("/'((?:[^'\\\\]|\\\\.)+)'\|trans/", $source, $matches);
        $used = array_map(stripslashes(...), $matches[1]);

        $this->assertGreaterThan(30, count($used));
        $this->assertSame([], array_values(array_diff($used, array_keys($this->catalogue('es')))));
    }

    public function testPageTitleIsSetByTheTemplateOnly(): void
    {
        $response = $this->controller()->index(new Request());

        $this->assertInstanceOf(Template::class, $response);
        $this->assertArrayNotHasKey('pagetitle', $response->data);
        $this->assertStringContainsString('<title>Watchdog error reporting diagnostics</title>', $this->html($response));
    }

    public function testConfigPageLinkIsTranslated(): void
    {
        $this->useLanguage('es');
        $template = new Template($this->config, 'admin:config.twig');

        ucowatchdog_hook_configpage($template);

        $link = end($template->data['links']);
        $this->assertSame(
            'Diagnóstico del envío de errores de Watchdog',
            Translate::translateSingularGettext($link['text']),
        );
    }

    private function useLanguage(string $language): void
    {
        Configuration::clearInternalState();
        $this->config = Configuration::loadFromArray([
            'module.enable' => ['admin' => true, 'ucowatchdog' => true],
            'language.default' => $language,
            'language.available' => ['en', 'es'],
            'secretsalt' => 'not-a-secret',
        ], '[ARRAY]', 'simplesaml');
        Configuration::setPreLoadedConfig($this->config, 'config.php');
    }

    private function controller(): DiagnosticsController
    {
        return new DiagnosticsController(
            $this->config,
            $this->createStub(Utils\Auth::class),
            new Menu(),
            Session::getSessionFromRequest(),
            $this->reporter,
        );
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function post(array $fields): Request
    {
        return new Request(request: $fields);
    }

    private function html(Response $response): string
    {
        $this->assertInstanceOf(Template::class, $response);

        return $response->getContents();
    }

    private function tokenFrom(string $html): string
    {
        preg_match('/name="csrf_token" value="([^"]+)"/', $html, $matches);

        return $matches[1] ?? self::fail('CSRF token not found');
    }

    /**
     * @return array<string, string>
     */
    private function catalogue(string $language): array
    {
        $po = (string) file_get_contents(
            __DIR__ . '/../locales/' . $language . '/LC_MESSAGES/ucowatchdog.po',
        );
        preg_match_all('/^msgid "(.+)"\nmsgstr "(.*)"$/m', $po, $matches);

        return array_combine(array_map(stripcslashes(...), $matches[1]), $matches[2]);
    }

    private function useReporter(WatchdogReporter $reporter): void
    {
        $this->reporter = $reporter;
        // The logging handler takes it from the holder
        Watchdog::install($reporter);
    }

    private function initReporter(bool $breakerOpen = false, string $dirSuffix = ''): RecordingTransport
    {
        $transport = new RecordingTransport();

        if (!$breakerOpen) {
            $this->useReporter(new WatchdogReporter(new WatchdogConfig(dsn: self::DSN), $transport));

            return $transport;
        }

        $this->breakerDir = sys_get_temp_dir() . '/ucowatchdog-test-' . bin2hex(random_bytes(6)) . $dirSuffix;
        mkdir($this->breakerDir);
        $this->useReporter(new WatchdogReporter(
            new WatchdogConfig(dsn: self::DSN, breakerTtl: 60, breakerDir: $this->breakerDir),
            httpClient: (new FakeHttpClient())->unreachable(),
        ));
        $this->reporter->handleException(new RuntimeException('collector down'));
        $this->assertTrue($this->reporter->isBreakerOpen());

        return $transport;
    }

    private static function moduleDir(): string
    {
        return Configuration::loadFromArray([])->getBaseDir() . 'modules/ucowatchdog';
    }
}
