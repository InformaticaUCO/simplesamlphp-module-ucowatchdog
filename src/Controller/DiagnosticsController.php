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
use SimpleSAML\Module\ucowatchdog\Logger\WatchdogLoggingHandler;
use SimpleSAML\Module\ucowatchdog\Watchdog;
use SimpleSAML\Module\ucowatchdog\WatchdogReporter;
use SimpleSAML\Session;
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
    private const CSRF_FIELD = 'csrf_token';
    private const CSRF_DATA_TYPE = 'ucowatchdog:csrf';
    private const CSRF_DATA_ID = 'diagnostics';

    private Configuration $config;
    private Utils\Auth $authUtils;
    private Menu $menu;
    private Session $session;
    private WatchdogReporter $reporter;

    public function __construct(
        ?Configuration $config = null,
        ?Utils\Auth $authUtils = null,
        ?Menu $menu = null,
        ?Session $session = null,
        ?WatchdogReporter $reporter = null,
    ) {
        $this->config = $config ?? Configuration::getInstance();
        $this->authUtils = $authUtils ?? new Utils\Auth();
        $this->menu = $menu ?? new Menu();
        $this->session = $session ?? Session::getSessionFromRequest();
        $this->reporter = $reporter ?? Watchdog::reporter();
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

        if (!$this->isCsrfTokenValid($request)) {
            // Answered here instead of thrown: an exception would be reported as an event
            Logger::warning('ucowatchdog: diagnostics request rejected, missing or invalid CSRF token');

            return $this->renderDiagnosticsTemplate(
                $this->buildStatusData(),
                [
                    'type' => 'error',
                    'message' => Translate::noop(
                        'The request is not valid or the page has expired. Nothing was triggered; try again.',
                    ),
                ],
            )->setStatusCode(Response::HTTP_FORBIDDEN);
        }

        $type = strtolower(trim((string) $request->request->get('type', 'saml')));

        if ($type === 'reset') {
            $this->reporter->resetBreaker();

            return $this->renderDiagnosticsTemplate(
                $this->buildStatusData(),
                [
                    'type' => 'success',
                    'message' => Translate::noop('Circuit breaker reset. The next event will be sent.'),
                ],
            );
        }

        if ($type === 'log') {
            Logger::notice('ucowatchdog diagnostic breadcrumb before error log');
            Logger::error('Diagnostic error log triggered from ucowatchdog admin page');

            return $this->renderDiagnosticsTemplate(
                $this->buildStatusData(),
                [
                    'type' => 'success',
                    'message' => Translate::noop(
                        'Test error logged with a preceding breadcrumb. Check your GlitchTip/Sentry dashboard.',
                    ),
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
        $watchdogConfig = $this->reporter->getConfig();

        return [
            'enabled' => $this->reporter->isEnabled(),
            'init_error' => $this->reporter->getInitError(),
            'dsn_configured' => $watchdogConfig->isEnabled(),
            'environment' => $watchdogConfig->environment,
            'release' => $watchdogConfig->release,
            'send_default_pii' => $watchdogConfig->sendDefaultPii,
            ...WatchdogLoggingHandler::status(),
            'log_capture_level' => $watchdogConfig->logCaptureLevel,
            'max_log_events_per_request' => $watchdogConfig->maxLogEventsPerRequest,
            'breaker_open' => $this->reporter->isBreakerOpen(),
            'breaker_ttl' => $watchdogConfig->breakerTtl,
            'ignored_error_codes' => $watchdogConfig->ignoredErrorCodes,
            'errorreporting_form_enabled' => $this->config->getOptionalBoolean('errorreporting', true),
        ];
    }

    /**
     * @param array<string, mixed> $status
     * @param array{type: 'success'|'error', message: string}|null $flash
     */
    private function renderDiagnosticsTemplate(array $status, ?array $flash = null): Template
    {
        $t = new Template($this->config, 'ucowatchdog:diagnostics.twig');
        $t->data['status'] = $status;
        $t->data['flash'] = $flash;
        $t->data['csrfField'] = self::CSRF_FIELD;
        $t->data['csrfToken'] = $this->csrfToken();
        $t->data['triggerUrl'] = Module::getModuleURL('ucowatchdog/diagnostics/trigger');
        $t->data['jsonStatusUrl'] = Module::getModuleURL('ucowatchdog/diagnostics', ['format' => 'json']);

        $this->menu->addOption('logout', $this->authUtils->getAdminLogoutURL(), Translate::noop('Log out'));

        return $this->menu->insert($t);
    }

    private function csrfToken(): string
    {
        $token = $this->session->getData(self::CSRF_DATA_TYPE, self::CSRF_DATA_ID);
        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $this->session->setData(
                self::CSRF_DATA_TYPE,
                self::CSRF_DATA_ID,
                $token,
                Session::DATA_TIMEOUT_SESSION_END,
            );
        }

        return $token;
    }

    private function isCsrfTokenValid(Request $request): bool
    {
        $expected = $this->session->getData(self::CSRF_DATA_TYPE, self::CSRF_DATA_ID);
        // all(): InputBag::get() throws on a non-scalar value
        $given = $request->request->all()[self::CSRF_FIELD] ?? null;

        return is_string($expected) && $expected !== '' && is_string($given) && hash_equals($expected, $given);
    }
}
