<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use Closure;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\HttpClient\Request;
use Sentry\HttpClient\Response;
use Sentry\Options;
use Throwable;

final class FakeHttpClient implements HttpClientInterface
{
    public int $attempts = 0;

    /** @var string[] */
    public array $bodies = [];

    public int $status = 200;

    public string $error = '';

    public ?Throwable $throw = null;

    public ?Closure $during = null;

    public function sendRequest(Request $request, Options $options): Response
    {
        $this->attempts++;
        $this->bodies[] = (string) $request->getStringBody();
        if ($this->during !== null) {
            ($this->during)();
        }
        if ($this->throw !== null) {
            throw $this->throw;
        }

        return new Response($this->status, [], $this->error);
    }

    public function unreachable(): self
    {
        $this->status = 0;
        $this->error = 'cURL Error (7) Failed to connect';

        return $this;
    }
}
