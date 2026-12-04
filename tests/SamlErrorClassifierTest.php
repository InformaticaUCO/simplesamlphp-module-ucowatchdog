<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SimpleSAML\Module\ucowatchdog\SamlErrorClassifier;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use Throwable;

final class SamlErrorClassifierTest extends TestCase
{
    public function testIgnoresDefaultClientNoiseCodes(): void
    {
        $config = new WatchdogConfig(dsn: 'https://key@glitchtip.example.org/1');

        foreach (['NOSTATE', 'NOTFOUND', 'NOTFOUNDREASON', 'METHODNOTALLOWED', 'USERABORTED', 'WRONGUSERPASS'] as $code) {
            $err = $this->createFakeSspError($code);
            $this->assertTrue(SamlErrorClassifier::shouldIgnore($err, $config), "Expected {$code} to be ignored");
        }
    }

    public function testDoesNotIgnoreServerOrSamlIntegrationErrors(): void
    {
        $config = new WatchdogConfig(dsn: 'https://key@glitchtip.example.org/1');

        foreach (['METADATANOTFOUND', 'PROCESSAUTHNREQUEST', 'PROCESSASSERTION', 'AUTHSOURCEERROR', 'LDAPERROR', 'UNHANDLEDEXCEPTION', 'CONFIG'] as $code) {
            $err = $this->createFakeSspError($code);
            $this->assertFalse(SamlErrorClassifier::shouldIgnore($err, $config), "Expected {$code} NOT to be ignored");
        }

        $this->assertFalse(SamlErrorClassifier::shouldIgnore(new RuntimeException('DB connection failed'), $config));
    }

    public function testRespectsCustomIgnoredExceptions(): void
    {
        $config = WatchdogConfig::fromArray([
            'dsn' => 'https://key@glitchtip.example.org/1',
            'ignored_exceptions' => [RuntimeException::class],
        ]);

        $this->assertTrue(SamlErrorClassifier::shouldIgnore(new RuntimeException('Ignored'), $config));
    }

    public function testExtractsSamlContextAndScrubsSensitiveParameters(): void
    {
        $cause = new class (
            'urn:oasis:names:tc:SAML:2.0:status:Responder',
            'urn:oasis:names:tc:SAML:2.0:status:AuthnFailed',
            'Upstream IdP failed'
        ) extends RuntimeException {
            public function __construct(
                private string $status,
                private ?string $subStatus,
                private ?string $statusMessage,
            ) {
                parent::__construct($status);
            }

            public function getStatus(): string
            {
                return $this->status;
            }

            public function getSubStatus(): ?string
            {
                return $this->subStatus;
            }

            public function getStatusMessage(): ?string
            {
                return $this->statusMessage;
            }
        };

        $err = $this->createFakeSspError('METADATANOTFOUND', [
            '%ENTITYID%' => 'https://sp.example.org/shibboleth',
            'password' => 'supersecret',
            'SAMLResponse' => 'base64payload',
        ], $cause);

        $ctx = SamlErrorClassifier::extractContext($err, 'ab12cd34ef');

        $this->assertSame('METADATANOTFOUND', $ctx['tags']['saml.error_code']);
        $this->assertSame('https://sp.example.org/shibboleth', $ctx['tags']['saml.sp_entity_id']);
        $this->assertSame('ab12cd34ef', $ctx['tags']['track_id']);
        $this->assertSame('Responder', $ctx['tags']['saml.status']);
        $this->assertSame('AuthnFailed', $ctx['tags']['saml.sub_status']);
        $this->assertSame('Upstream IdP failed', $ctx['extra']['saml_status_message']);
        $this->assertSame(SamlErrorClassifier::REDACTED, $ctx['extra']['saml_parameters']['password']);
        $this->assertSame(SamlErrorClassifier::REDACTED, $ctx['extra']['saml_parameters']['SAMLResponse']);
        $this->assertSame('https://sp.example.org/shibboleth', $ctx['extra']['saml_parameters']['%ENTITYID%']);
    }

    public function testExtractsAuthSourceAndFallbackQuerySpEntityId(): void
    {
        $err = new class ('example-ldap') extends RuntimeException {
            public function __construct(private string $authSource)
            {
                parent::__construct('AUTHSOURCEERROR');
            }

            public function getErrorCode(): string
            {
                return 'AUTHSOURCEERROR';
            }

            public function getAuthSource(): string
            {
                return $this->authSource;
            }
        };

        $ctx = SamlErrorClassifier::extractContext($err, '_NOTRACKIDYET_', ['spentityid' => 'https://sp.example.org/']);

        $this->assertSame('AUTHSOURCEERROR', $ctx['tags']['saml.error_code']);
        $this->assertSame('example-ldap', $ctx['tags']['saml.authsource']);
        $this->assertSame('https://sp.example.org/', $ctx['tags']['saml.sp_entity_id']);
        $this->assertArrayNotHasKey('track_id', $ctx['tags']);
    }

    public function testParsesTrackIdAndDetectsStatLines(): void
    {
        $errLine = 'Dec  3 14:00:00 simplesamlphp ERR [9f8e7d6c5b] Failed to bind LDAP';
        $statLine = 'Dec  3 14:00:00 simplesamlphp NOTICE STAT [9f8e7d6c5b] saml20-idp-SSO ...';

        $this->assertSame('9f8e7d6c5b', SamlErrorClassifier::extractTrackIdFromLogLine($errLine));
        $this->assertFalse(SamlErrorClassifier::isStatLogLine($errLine));
        $this->assertTrue(SamlErrorClassifier::isStatLogLine($statLine));
    }

    public function testScrubsNestedSensitiveKeys(): void
    {
        $scrubbed = SamlErrorClassifier::scrubArray([
            'Authorization' => 'Bearer xyz',
            'Cookie' => 'SimpleSAMLSessionID=123',
            'nested' => [
                'user_password' => 'secret',
                'safe_field' => 'ok',
            ],
        ]);

        $this->assertSame(SamlErrorClassifier::REDACTED, $scrubbed['Authorization']);
        $this->assertSame(SamlErrorClassifier::REDACTED, $scrubbed['Cookie']);
        $this->assertSame(SamlErrorClassifier::REDACTED, $scrubbed['nested']['user_password']);
        $this->assertSame('ok', $scrubbed['nested']['safe_field']);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function createFakeSspError(string $errorCode, array $parameters = [], ?Throwable $previous = null): Throwable
    {
        return new class ($errorCode, $parameters, $previous) extends RuntimeException {
            /** @param array<string, mixed> $parameters */
            public function __construct(
                private string $errorCode,
                private array $parameters,
                ?Throwable $previous,
            ) {
                parent::__construct($errorCode, 0, $previous);
            }

            public function getErrorCode(): string
            {
                return $this->errorCode;
            }

            /** @return array<string, mixed> */
            public function getParameters(): array
            {
                return $this->parameters;
            }
        };
    }
}
