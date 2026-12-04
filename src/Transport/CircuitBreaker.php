<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog\Transport;

/**
 * Collector failure state shared by all requests through a marker file.
 */
final class CircuitBreaker
{
    private readonly ?string $marker;

    public function __construct(?string $dir, private readonly int $ttl, string $key)
    {
        $this->marker = $dir === null || $dir === ''
            ? null
            : rtrim($dir, '/') . '/ucowatchdog-breaker-' . substr(hash('sha256', $key), 0, 16);
    }

    public function isOpen(): bool
    {
        $age = $this->age();

        return $age !== null && $age >= 0 && $age < $this->ttl;
    }

    public function allowsSend(): bool
    {
        $age = $this->age();

        if ($age === null) {
            return true;
        }
        if ($this->isOpen()) {
            return false;
        }

        // Claim the retry so concurrent requests do not all probe a dead collector
        @touch((string) $this->marker);

        return true;
    }

    /**
     * @return bool whether this failure opened the breaker (false for a failed retry)
     */
    public function recordFailure(): bool
    {
        if ($this->marker === null) {
            return false;
        }

        $existed = $this->age() !== null;

        return @touch($this->marker) && !$existed;
    }

    public function reset(): void
    {
        if ($this->age() !== null) {
            @unlink((string) $this->marker);
        }
    }

    private function age(): ?int
    {
        if ($this->marker === null) {
            return null;
        }

        clearstatcache(true, $this->marker);
        $mtime = @filemtime($this->marker);

        return $mtime === false ? null : time() - $mtime;
    }
}
