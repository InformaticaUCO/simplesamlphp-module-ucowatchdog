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
        $this->marker = $ttl <= 0 || $dir === null || $dir === ''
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
     * @return ?FailureOutcome null without a TTL: the pause is not meant to be shared
     */
    public function recordFailure(): ?FailureOutcome
    {
        if ($this->ttl <= 0) {
            return null;
        }

        $existed = $this->age() !== null;
        if ($this->marker === null || !@touch($this->marker)) {
            return FailureOutcome::NotShared;
        }

        return $existed ? FailureOutcome::AlreadyOpen : FailureOutcome::Opened;
    }

    /**
     * Whether a failure would not reach other requests, or its pause could not be ended. Always false without a TTL.
     */
    public function cannotShare(): bool
    {
        if ($this->ttl <= 0) {
            return false;
        }
        if ($this->marker === null) {
            return true;
        }
        // Also clears the stat cache for the checks below
        if ($this->age() !== null && !is_writable($this->marker)) {
            return true;
        }

        // Needed with a marker too: reset() deletes it
        $dir = dirname($this->marker);

        return !@is_dir($dir) || !@is_writable($dir);
    }

    /**
     * @return bool whether it is closed afterwards
     */
    public function reset(): bool
    {
        if ($this->age() !== null) {
            @unlink((string) $this->marker);
        }

        return !$this->isOpen();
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
