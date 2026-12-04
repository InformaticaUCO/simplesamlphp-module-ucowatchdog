<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog;

use Sentry\Event;
use Sentry\Stacktrace;

/**
 * Decides what is removed from an event before it leaves the Identity Provider.
 */
final class Scrubber
{
    private const REDACTED = '[Filtered]';

    /** @var string[] */
    private const SENSITIVE_KEYS = [
        'password',
        'passwd',
        'pass',
        'secret',
        'token',
        'authorization',
        'cookie',
        'set-cookie',
        'samlresponse',
        'php_auth_pw',
        'simplesamlsessionid',
        'simplesamlauthtoken',
        'state',
        'authstate',
    ];

    /**
     * Request body fields whose value is sent; any other value may be a credential.
     *
     * @var string[]
     */
    private const BODY_ALLOWED_KEYS = [
        'samlrequest',
        'relaystate',
        'username',
    ];

    public static function scrubEvent(Event $event): Event
    {
        $request = $event->getRequest();
        if ($request !== []) {
            if (isset($request['headers']) && is_array($request['headers'])) {
                $request['headers'] = self::scrubArray($request['headers']);
            }
            if (isset($request['data'])) {
                $request['data'] = self::scrubBody($request['data']);
            }
            if (isset($request['cookies'])) {
                $request['cookies'] = [];
            }
            $event->setRequest($request);
        }

        foreach ($event->getContexts() as $name => $context) {
            $event->setContext($name, self::scrubArray($context));
        }

        self::dropFrameVars($event->getStacktrace());
        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(self::scrubMessage($exception->getValue()));
            self::dropFrameVars($exception->getStacktrace());
        }

        return $event;
    }

    /**
     * Function arguments, present when zend.exception_ignore_args is off: any of them may be a credential.
     */
    private static function dropFrameVars(?Stacktrace $stacktrace): void
    {
        foreach ($stacktrace?->getFrames() ?? [] as $frame) {
            $frame->setVars([]);
        }
    }

    /**
     * SimpleSAML\Error\Error puts its parameters in the message as JSON.
     */
    private static function scrubMessage(string $message): string
    {
        $data = json_decode($message, true);
        if (!is_array($data)) {
            return $message;
        }

        $scrubbed = self::scrubArray($data);

        // Unchanged messages are not encoded again, to keep their grouping
        return $scrubbed === $data ? $message : (json_encode($scrubbed) ?: self::REDACTED);
    }

    /**
     * Scrub sensitive values recursively from an associative array.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function scrubArray(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                $result[$key] = self::REDACTED;
                continue;
            }

            if (is_array($value)) {
                $result[$key] = self::scrubArray($value);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * Keep the field names of a request body and only the values of allow-listed fields.
     *
     * @return array<mixed>|string
     */
    private static function scrubBody(mixed $body): array|string
    {
        if (!is_array($body)) {
            return self::REDACTED;
        }

        $result = [];
        foreach ($body as $key => $value) {
            $allowed = is_string($key) && is_string($value)
                && in_array(strtolower($key), self::BODY_ALLOWED_KEYS, true);
            $result[$key] = $allowed ? $value : self::REDACTED;
        }

        return $result;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower(trim($key, " \t\n\r\0\x0B%"));
        foreach (self::SENSITIVE_KEYS as $sensitive) {
            if ($normalized === $sensitive || str_contains($normalized, $sensitive)) {
                return true;
            }
        }

        return false;
    }
}
