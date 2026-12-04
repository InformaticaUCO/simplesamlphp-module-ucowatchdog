<?php

declare(strict_types=1);

namespace SimpleSAML\Module\ucowatchdog;

use SimpleSAML\Error\Exception as SspException;
use Throwable;

/**
 * Classifies SimpleSAMLphp / SAML exceptions, decides whether they are
 * expected client noise, extracts SAML tags/context, and scrubs sensitive data.
 */
final class SamlErrorClassifier
{
    public const REDACTED = '[Filtered]';

    /** Sentry's limit for tag values, which the SDK does not enforce. */
    private const MAX_TAG_LENGTH = 200;

    public static function shouldIgnore(Throwable $exception, WatchdogConfig $config): bool
    {
        foreach ($config->ignoredExceptions as $ignoredClass) {
            if ($exception::class === $ignoredClass || is_a($exception, $ignoredClass)) {
                return true;
            }
        }

        $errorCode = self::extractErrorCode($exception);
        if ($errorCode !== null && in_array(strtoupper($errorCode), $config->ignoredErrorCodes, true)) {
            return true;
        }

        return false;
    }

    /**
     * Extract structured SAML tags and extra context from an exception chain.
     *
     * @param array<string, mixed> $queryParams Optional query parameters (e.g. $_GET) for safe SP hints
     * @return array{tags: array<string, string>, extra: array<string, mixed>}
     */
    public static function extractContext(Throwable $exception, ?string $trackId = null, array $queryParams = []): array
    {
        $tags = [
            'exception.class' => $exception::class,
        ];
        $extra = [];

        if ($trackId !== null && $trackId !== '' && $trackId !== '_NOTRACKIDYET_') {
            $tags['track_id'] = $trackId;
        }

        $current = $exception;
        $depth = 0;
        while ($current !== null && $depth < 5) {
            $errorCode = self::extractErrorCode($current);
            if ($errorCode !== null && !isset($tags['saml.error_code'])) {
                $tags['saml.error_code'] = $errorCode;
            }

            if (method_exists($current, 'getParameters')) {
                $params = $current->getParameters();
                if (is_array($params) && $params !== []) {
                    $sanitized = self::scrubArray($params);
                    if (!isset($extra['saml_parameters'])) {
                        $extra['saml_parameters'] = $sanitized;
                    }
                    $spEntityId = self::firstParam($params, ['%ENTITYID%', 'ENTITYID', '%SP%', 'SP']);
                    if ($spEntityId !== null && !isset($tags['saml.sp_entity_id'])) {
                        $tags['saml.sp_entity_id'] = $spEntityId;
                    }
                    $idpEntityId = self::firstParam($params, ['%IDP%', 'IDP']);
                    if ($idpEntityId !== null && !isset($tags['saml.idp_entity_id'])) {
                        $tags['saml.idp_entity_id'] = $idpEntityId;
                    }
                }
            }

            if (method_exists($current, 'getAuthSource')) {
                $authSource = $current->getAuthSource();
                if (is_string($authSource) && $authSource !== '' && !isset($tags['saml.authsource'])) {
                    $tags['saml.authsource'] = $authSource;
                }
            }

            if (method_exists($current, 'getStatus')) {
                $status = $current->getStatus();
                if (is_string($status) && $status !== '' && !isset($tags['saml.status'])) {
                    $tags['saml.status'] = self::shortenSamlStatus($status);
                }
            }
            if (method_exists($current, 'getSubStatus')) {
                $subStatus = $current->getSubStatus();
                if (is_string($subStatus) && $subStatus !== '' && !isset($tags['saml.sub_status'])) {
                    $tags['saml.sub_status'] = self::shortenSamlStatus($subStatus);
                }
            }
            if (method_exists($current, 'getStatusMessage')) {
                $statusMessage = $current->getStatusMessage();
                if (is_string($statusMessage) && $statusMessage !== '' && !isset($extra['saml_status_message'])) {
                    $extra['saml_status_message'] = $statusMessage;
                }
            }

            // SimpleSAMLphp errors keep their cause apart from the previous exception
            $cause = $current instanceof SspException ? $current->getCause() : null;
            $current = $cause ?? $current->getPrevious();
            $depth++;
        }

        if (!isset($tags['saml.sp_entity_id'])) {
            foreach (['spentityid', 'spEntityId', 'entityID', 'EntityID'] as $key) {
                if (isset($queryParams[$key]) && is_string($queryParams[$key]) && trim($queryParams[$key]) !== '') {
                    $tags['saml.sp_entity_id'] = trim($queryParams[$key]);
                    break;
                }
            }
        }

        return [
            'tags' => array_map(
                static fn (string $value): string => mb_substr($value, 0, self::MAX_TAG_LENGTH, 'UTF-8'),
                $tags,
            ),
            'extra' => $extra,
        ];
    }

    public static function extractErrorCode(Throwable $exception): ?string
    {
        if (method_exists($exception, 'getErrorCode')) {
            $code = $exception->getErrorCode();
            if (is_string($code) && $code !== '') {
                return $code;
            }
        }

        return null;
    }

    /**
     * Scrub sensitive values recursively from an associative array.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public static function scrubArray(array $data): array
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
    public static function scrubBody(mixed $body): array|string
    {
        if (!is_array($body)) {
            return self::REDACTED;
        }

        $result = [];
        foreach ($body as $key => $value) {
            $allowed = is_string($key) && is_string($value)
                && in_array(strtolower($key), WatchdogConfig::BODY_ALLOWED_KEYS, true);
            $result[$key] = $allowed ? $value : self::REDACTED;
        }

        return $result;
    }

    public static function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower(trim($key, " \t\n\r\0\x0B%"));
        foreach (WatchdogConfig::SENSITIVE_KEYS as $sensitive) {
            if ($normalized === $sensitive || str_contains($normalized, $sensitive)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $params
     * @param string[] $keys
     */
    private static function firstParam(array $params, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($params[$key]) && is_string($params[$key]) && trim($params[$key]) !== '') {
                return trim($params[$key]);
            }
        }

        return null;
    }

    private static function shortenSamlStatus(string $status): string
    {
        $prefix = 'urn:oasis:names:tc:SAML:2.0:status:';
        if (str_starts_with($status, $prefix)) {
            return substr($status, strlen($prefix));
        }

        return $status;
    }
}
