<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog\Transport;

use Closure;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\HttpClient\Request;
use Sentry\HttpClient\Response;
use Sentry\Options;
use Throwable;

/**
 * Stops every later SDK send of the request, including the ones the SDK makes
 * on its own, after the first one that fails.
 */
final class StopOnFailureHttpClient implements HttpClientInterface
{
    private bool $failed = false;


    /**
     * @param \Closure(string): void $warn
     */
    public function __construct(
        private readonly HttpClientInterface $inner,
        private readonly Closure $warn,
    ) {
    }


    public function sendRequest(Request $request, Options $options): Response
    {
        if ($this->failed) {
            return new Response(0, [], 'ucowatchdog: an earlier send in this request failed');
        }

        try {
            $response = $this->inner->sendRequest($request, $options);
        } catch (Throwable $exception) {
            $this->fail();

            throw $exception;
        }

        if ($response->getStatusCode() === 0 || $response->getStatusCode() >= 500) {
            $this->fail();
        }

        return $response;
    }


    private function fail(): void
    {
        $this->failed = true;
        try {
            ($this->warn)('ucowatchdog: collector unreachable, nothing else is sent in this request');
        } catch (Throwable) {
            // Never let the warning break the request
        }
    }
}
