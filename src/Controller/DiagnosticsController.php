<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog\Controller;

use RuntimeException;
use SimpleSAML\Configuration;
use SimpleSAML\Error\MetadataNotFound;
use SimpleSAML\Error\NoState;
use SimpleSAML\Locale\Translate;
use SimpleSAML\Logger;
use SimpleSAML\Module;
use SimpleSAML\Module\admin\Controller\Menu;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;
use SimpleSAML\Utils;
use SimpleSAML\XHTML\Template;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin-only diagnostics page and trigger actions to verify GlitchTip/Sentry
 * error reporting integration.
 */
final class DiagnosticsController
{
    private Configuration $config;
    private Utils\Auth $authUtils;
    private Menu $menu;

    public function __construct(
        ?Configuration $config = null,
        ?Utils\Auth $authUtils = null,
        ?Menu $menu = null,
    ) {
        $this->config = $config ?? Configuration::getInstance();
        $this->authUtils = $authUtils ?? new Utils\Auth();
        $this->menu = $menu ?? new Menu();
    }

    public function index(Request $request): Response
    {
        $this->authUtils->requireAdmin();

        $status = $this->buildStatusData();
        if (strtolower((string) $request->query->get('format', '')) === 'json') {
            return new JsonResponse($status);
        }

        return $this->renderDiagnosticsTemplate($status);
    }

    public function trigger(Request $request): Response
    {
        $this->authUtils->requireAdmin();

        $type = strtolower(trim((string) $request->request->get('type', 'saml')));

        if ($type === 'reset') {
            WatchdogReporter::resetBreaker();

            return $this->renderDiagnosticsTemplate(
                $this->buildStatusData(),
                ['type' => 'reset', 'message' => 'Circuit breaker reset. The next event will be sent.'],
            );
        }

        if ($type === 'log') {
            Logger::notice('ucowatchdog diagnostic breadcrumb before error log');
            Logger::error('Diagnostic error log triggered from ucowatchdog admin page');

            return $this->renderDiagnosticsTemplate(
                $this->buildStatusData(),
                [
                    'type' => 'log',
                    'message' => 'Test error logged via SimpleSAML\\Logger::error() with a preceding breadcrumb. Check your GlitchTip/Sentry dashboard.',
                ],
            );
        }

        if ($type === 'exception') {
            Logger::notice('ucowatchdog diagnostic breadcrumb before unhandled RuntimeException');
            throw new RuntimeException('Diagnostic unhandled exception triggered from ucowatchdog admin page');
        }

        if ($type === 'ignored') {
            Logger::notice('ucowatchdog diagnostic breadcrumb before ignored NoState error');
            throw new NoState();
        }

        // Default: 'saml' — real SAML error with SP entityID and trackId
        Logger::notice('ucowatchdog diagnostic breadcrumb before SAML MetadataNotFound error');
        throw new MetadataNotFound('https://example.org/sp/watchdog-test');
    }

    /**
     * @return array<string, mixed>
     */
    private function buildStatusData(): array
    {
        $watchdogConfig = WatchdogReporter::getConfig();

        return [
            'enabled' => WatchdogReporter::isEnabled(),
            'init_error' => WatchdogReporter::getInitError(),
            'dsn_configured' => $watchdogConfig->isEnabled(),
            'environment' => $watchdogConfig->environment,
            'release' => $watchdogConfig->release,
            'traces_sample_rate' => $watchdogConfig->tracesSampleRate,
            'send_default_pii' => $watchdogConfig->sendDefaultPii,
            'inner_logging_handler' => $watchdogConfig->innerLoggingHandler,
            'log_capture_level' => $watchdogConfig->logCaptureLevel,
            'max_log_events_per_request' => $watchdogConfig->maxLogEventsPerRequest,
            'breaker_open' => WatchdogReporter::isBreakerOpen(),
            'breaker_ttl' => $watchdogConfig->breakerTtl,
            'ignored_error_codes' => $watchdogConfig->ignoredErrorCodes,
            'errorreporting_form_enabled' => $this->config->getOptionalBoolean('errorreporting', true),
        ];
    }

    /**
     * @param array<string, mixed> $status
     * @param array{type: string, message: string}|null $flash
     */
    private function renderDiagnosticsTemplate(array $status, ?array $flash = null): Template
    {
        $t = new Template($this->config, 'ucowatchdog:diagnostics.twig');
        $t->data['pagetitle'] = 'Watchdog Error Reporting Diagnostics';
        $t->data['status'] = $status;
        $t->data['flash'] = $flash;
        $t->data['triggerUrl'] = Module::getModuleURL('ucowatchdog/diagnostics/trigger');
        $t->data['jsonStatusUrl'] = Module::getModuleURL('ucowatchdog/diagnostics', ['format' => 'json']);

        $this->menu->addOption('logout', $this->authUtils->getAdminLogoutURL(), Translate::noop('Log out'));

        return $this->menu->insert($t);
    }
}
