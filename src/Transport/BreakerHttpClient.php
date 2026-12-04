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
 * Gates every SDK send (including the ones the SDK makes on its own) behind
 * the circuit breaker and trips it on real transport failures only.
 */
final class BreakerHttpClient implements HttpClientInterface
{
    // Covers the rest of the request when the marker cannot be written
    private bool $failed = false;

    public function __construct(
        private readonly HttpClientInterface $inner,
        private readonly CircuitBreaker $breaker,
        private readonly ?Closure $onTrip = null,
    ) {
    }

    public function sendRequest(Request $request, Options $options): Response
    {
        if ($this->failed || !$this->breaker->allowsSend()) {
            return new Response(0, [], 'ucowatchdog circuit breaker is open');
        }

        try {
            $response = $this->inner->sendRequest($request, $options);
        } catch (Throwable $exception) {
            $this->fail();

            throw $exception;
        }

        if ($response->getStatusCode() === 0 || $response->getStatusCode() >= 500) {
            $this->fail();
        } else {
            $this->breaker->reset();
        }

        return $response;
    }

    private function fail(): void
    {
        $this->failed = true;
        if ($this->breaker->recordFailure() && $this->onTrip !== null) {
            ($this->onTrip)();
        }
    }
}
