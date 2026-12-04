<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use InvalidArgumentException;
use Locale;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\Event;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use SimpleSAML\Configuration;
use SimpleSAML\Locale\Translate;
use SimpleSAML\Logger;
use SimpleSAML\Logger\ErrorLogLoggingHandler;
use SimpleSAML\Module\admin\Controller\Menu;
use SimpleSAML\Module\ucowatchdog\Controller\DiagnosticsController;
use SimpleSAML\Module\ucowatchdog\Logger\WatchdogLoggingHandler;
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
        Logger::setLogLevel(Logger::INFO);
        Logger::setLoggingHandler(
            new WatchdogLoggingHandler($this->config, new CustomLoggingHandler($this->config)),
        );
        // The handler initializes the reporter; each test does it with its own config
        WatchdogReporter::resetForTests();
    }

    protected function tearDown(): void
    {
        WatchdogReporter::resetForTests();
        Logger::setLoggingHandler(null);
        Session::clearInternalState();
        unset($_SERVER['REQUEST_URI']);
        Configuration::clearInternalState();
        Locale::setDefault($this->defaultLocale);

        if ($this->breakerDir !== null) {
            array_map('unlink', glob($this->breakerDir . '/*') ?: []);
            rmdir($this->breakerDir);
            $this->breakerDir = null;
        }
    }

    public function testJsonStatusReportsFailedInit(): void
    {
        WatchdogReporter::init(new WatchdogConfig(dsn: 'not-a-dsn'));

        $status = $this->jsonStatus();

        $this->assertFalse($status['enabled']);
        $this->assertStringContainsString('DSN must contain a scheme', $status['init_error']);
    }

    public function testJsonStatusHasNoInitErrorWhenDsnIsEmpty(): void
    {
        WatchdogReporter::init(new WatchdogConfig(dsn: ''));

        $status = $this->jsonStatus();

        $this->assertFalse($status['enabled']);
        $this->assertArrayHasKey('init_error', $status);
        $this->assertNull($status['init_error']);
    }

    public function testShowsTheInnerHandlerInUseInsteadOfTheConfiguredOne(): void
    {
        WatchdogReporter::init(new WatchdogConfig(innerLoggingHandler: 'syslog'));

        $status = $this->jsonStatus();
        $html = $this->html($this->controller()->index(new Request()));

        $this->assertSame(WatchdogLoggingHandler::class, $status['logging_handler']);
        $this->assertSame(CustomLoggingHandler::class, $status['inner_logging_handler']);
        $this->assertNull($status['inner_logging_handler_error']);
        $this->assertStringContainsString('<code>' . WatchdogLoggingHandler::class . '</code>', $html);
        $this->assertStringContainsString('<code>' . CustomLoggingHandler::class . '</code>', $html);
        $this->assertStringNotContainsString('Not usable', $html);
        $this->assertStringNotContainsString('Not in use', $html);
    }

    public function testShowsWhyTheInnerHandlerWasRejected(): void
    {
        WatchdogReporter::init(new WatchdogConfig(innerLoggingHandler: 'sylog'));
        try {
            new WatchdogLoggingHandler($this->config);
            $this->fail('The inner handler was accepted');
        } catch (InvalidArgumentException) {
            Logger::setLoggingHandler(new ErrorLogLoggingHandler($this->config));
        }

        $status = $this->jsonStatus();
        $html = $this->html($this->controller()->index(new Request()));

        $this->assertSame(ErrorLogLoggingHandler::class, $status['logging_handler']);
        $this->assertNull($status['inner_logging_handler']);
        $this->assertStringContainsString("'sylog'", $status['inner_logging_handler_error']);
        $this->assertStringContainsString('<code>' . ErrorLogLoggingHandler::class . '</code>', $html);
        $this->assertMatchesRegularExpression('#Not usable</strong>: .*sylog#', $html);
    }

    public function testShowsThatTheWatchdogHandlerIsNotInUse(): void
    {
        Logger::setLoggingHandler(new ErrorLogLoggingHandler($this->config));

        $status = $this->jsonStatus();
        $html = $this->html($this->controller()->index(new Request()));

        $this->assertSame(ErrorLogLoggingHandler::class, $status['logging_handler']);
        $this->assertNull($status['inner_logging_handler']);
        $this->assertNull($status['inner_logging_handler_error']);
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

        WatchdogReporter::flushPendingLog();
        $this->assertSame([], $transport->events);
    }

    public function testResetWithoutValidTokenLeavesTheBreakerOpen(): void
    {
        $this->initReporter(breakerOpen: true);

        $this->controller()->trigger($this->post(['type' => 'reset']));

        $this->assertTrue(WatchdogReporter::isBreakerOpen());
    }

    public function testTriggerWithValidTokenSendsTheLogEvent(): void
    {
        $transport = $this->initReporter();
        $controller = $this->controller();
        $token = $this->tokenFrom($this->html($controller->index(new Request())));

        $response = $controller->trigger($this->post(['type' => 'log', 'csrf_token' => $token]));
        WatchdogReporter::flushPendingLog();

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

        $controller->trigger($this->post(['type' => 'reset', 'csrf_token' => $token]));

        $this->assertFalse(WatchdogReporter::isBreakerOpen());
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

    /**
     * @return TransportInterface&object{events: Event[]}
     */
    private function initReporter(bool $breakerOpen = false): TransportInterface
    {
        $transport = new class () implements TransportInterface {
            /** @var Event[] */
            public array $events = [];

            public function send(Event $event): Result
            {
                $this->events[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        if (!$breakerOpen) {
            WatchdogReporter::init(new WatchdogConfig(dsn: self::DSN), $transport);

            return $transport;
        }

        $this->breakerDir = sys_get_temp_dir() . '/ucowatchdog-test-' . bin2hex(random_bytes(6));
        mkdir($this->breakerDir);
        WatchdogReporter::init(
            new WatchdogConfig(dsn: self::DSN, breakerTtl: 60, breakerDir: $this->breakerDir),
            httpClient: (new FakeHttpClient())->unreachable(),
        );
        WatchdogReporter::handleException(new RuntimeException('collector down'));
        $this->assertTrue(WatchdogReporter::isBreakerOpen());

        return $transport;
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonStatus(): array
    {
        $response = $this->controller()->index(new Request(['format' => 'json']));

        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function moduleDir(): string
    {
        return Configuration::loadFromArray([])->getBaseDir() . 'modules/ucowatchdog';
    }
}
