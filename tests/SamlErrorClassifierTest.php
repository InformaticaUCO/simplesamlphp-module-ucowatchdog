<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use SimpleSAML\Configuration;
use SimpleSAML\Error\AuthSource;
use SimpleSAML\Error\Error;
use SimpleSAML\Error\ErrorCodes;
use SimpleSAML\Error\InvalidCredential;
use SimpleSAML\Error\MetadataNotFound;
use SimpleSAML\Error\MethodNotAllowed;
use SimpleSAML\Error\NoState;
use SimpleSAML\Error\NotFound;
use SimpleSAML\Error\UnserializableException;
use SimpleSAML\Error\UserAborted;
use SimpleSAML\Module\saml\Error as SamlError;
use SimpleSAML\Module\ucowatchdog\SamlErrorClassifier;
use SimpleSAML\Module\ucowatchdog\WatchdogConfig;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Throwable;

final class SamlErrorClassifierTest extends TestCase
{
    private const DSN = 'https://key@glitchtip.example.org/1';

    /** @var array<string, mixed> */
    private array $server;

    protected function setUp(): void
    {
        // NotFound builds the current URL from the SimpleSAMLphp configuration and the request.
        Configuration::setPreLoadedConfig(Configuration::loadFromArray([]));
        $this->server = $_SERVER;
        $_SERVER['REQUEST_URI'] = '/simplesaml/module.php/missing';
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        Configuration::clearInternalState();
    }

    /**
     * @return array<string, array{callable(): Throwable}>
     */
    public static function defaultIgnoredErrors(): array
    {
        return [
            'NoState' => [static fn () => new NoState()],
            'NotFound' => [static fn () => new NotFound()],
            'NotFound with reason' => [static fn () => new NotFound('Unknown page')],
            'MethodNotAllowed' => [static fn () => new MethodNotAllowed(new Exception('POST not allowed'))],
            'UserAborted' => [static fn () => new UserAborted()],
            'WRONGUSERPASS' => [static fn () => new Error(ErrorCodes::WRONGUSERPASS)],
            'InvalidCredential' => [static fn () => new InvalidCredential('Wrong password')],
            'Symfony MethodNotAllowedHttpException' => [static fn () => new MethodNotAllowedHttpException(['GET'])],
        ];
    }

    #[DataProvider('defaultIgnoredErrors')]
    public function testIgnoresDefaultClientNoise(callable $newError): void
    {
        $error = $newError();
        $this->assertTrue(SamlErrorClassifier::shouldIgnore($error, new WatchdogConfig(dsn: self::DSN)));
        $this->assertTrue(SamlErrorClassifier::shouldIgnore($error, WatchdogConfig::fromArray(['dsn' => self::DSN])));
    }

    /**
     * @return array<string, array{callable(): Throwable}>
     */
    public static function reportedErrors(): array
    {
        return [
            'MetadataNotFound' => [static fn () => new MetadataNotFound('https://sp.example.org/')],
            'PROCESSAUTHNREQUEST' => [static fn () => new Error(ErrorCodes::PROCESSAUTHNREQUEST)],
            'PROCESSASSERTION' => [static fn () => new Error(ErrorCodes::PROCESSASSERTION)],
            'AuthSource' => [static fn () => new AuthSource('example-ldap', 'LDAP down')],
            'UNHANDLEDEXCEPTION' => [static fn () => new Error(ErrorCodes::UNHANDLEDEXCEPTION)],
            'CONFIG' => [static fn () => new Error(ErrorCodes::CONFIG)],
            'SAML status error' => [static fn () => new SamlError('urn:oasis:names:tc:SAML:2.0:status:Responder')],
            'RuntimeException' => [static fn () => new RuntimeException('DB connection failed')],
            'Error caused by an ignored one' => [static fn () => new Error(ErrorCodes::CONFIG, new NoState())],
        ];
    }

    #[DataProvider('reportedErrors')]
    public function testDoesNotIgnoreServerOrSamlIntegrationErrors(callable $newError): void
    {
        $this->assertFalse(SamlErrorClassifier::shouldIgnore($newError(), new WatchdogConfig(dsn: self::DSN)));
    }

    /**
     * @return array<string, array{string, callable(): Throwable}>
     */
    public static function errorsByCode(): array
    {
        return [
            'NoState' => ['NOSTATE', static fn () => new NoState()],
            'NotFound' => ['NOTFOUND', static fn () => new NotFound()],
            'NotFound with reason' => ['NOTFOUNDREASON', static fn () => new NotFound('Unknown page')],
            'MethodNotAllowed' => ['METHODNOTALLOWED', static fn () => new MethodNotAllowed(new Exception('POST not allowed'))],
            'UserAborted' => ['USERABORTED', static fn () => new UserAborted()],
            'WRONGUSERPASS' => ['WRONGUSERPASS', static fn () => new Error(ErrorCodes::WRONGUSERPASS)],
        ];
    }

    #[DataProvider('errorsByCode')]
    public function testRemovingCodeFromIgnoredErrorCodesReportsTheError(string $code, callable $newError): void
    {
        $config = WatchdogConfig::fromArray([
            'dsn' => self::DSN,
            'ignored_error_codes' => array_values(array_diff(WatchdogConfig::DEFAULT_IGNORED_ERROR_CODES, [$code])),
        ]);

        $this->assertFalse(SamlErrorClassifier::shouldIgnore($newError(), $config));
    }

    public function testRespectsCustomIgnoredExceptions(): void
    {
        $config = WatchdogConfig::fromArray([
            'dsn' => self::DSN,
            'ignored_exceptions' => [RuntimeException::class],
        ]);

        $this->assertTrue(SamlErrorClassifier::shouldIgnore(new RuntimeException('Ignored'), $config));
    }

    public function testExtractsSamlContextAndScrubsSensitiveParameters(): void
    {
        $err = new Error([
            ErrorCodes::METADATANOTFOUND,
            '%ENTITYID%' => 'https://sp.example.org/shibboleth',
            'password' => 'supersecret',
            'SAMLResponse' => 'base64payload',
        ]);

        $ctx = SamlErrorClassifier::extractContext($err, 'ab12cd34ef');

        $this->assertSame('METADATANOTFOUND', $ctx['tags']['saml.error_code']);
        $this->assertSame('https://sp.example.org/shibboleth', $ctx['tags']['saml.sp_entity_id']);
        $this->assertSame('ab12cd34ef', $ctx['tags']['track_id']);
        $this->assertSame(SamlErrorClassifier::REDACTED, $ctx['extra']['saml_parameters']['password']);
        $this->assertSame(SamlErrorClassifier::REDACTED, $ctx['extra']['saml_parameters']['SAMLResponse']);
        $this->assertSame('https://sp.example.org/shibboleth', $ctx['extra']['saml_parameters']['%ENTITYID%']);
    }

    public function testExtractsSamlStatusFromPreviousException(): void
    {
        $samlError = new SamlError(
            'urn:oasis:names:tc:SAML:2.0:status:Responder',
            'urn:oasis:names:tc:SAML:2.0:status:AuthnFailed',
            'Upstream IdP failed',
        );

        $ctx = SamlErrorClassifier::extractContext(new RuntimeException('Login failed', 0, $samlError));

        $this->assertSame(RuntimeException::class, $ctx['tags']['exception.class']);
        $this->assertSame('Responder', $ctx['tags']['saml.status']);
        $this->assertSame('AuthnFailed', $ctx['tags']['saml.sub_status']);
        $this->assertSame('Upstream IdP failed', $ctx['extra']['saml_status_message']);
    }

    /**
     * @return array<string, array{callable(Throwable): Throwable}>
     */
    public static function causeWrappers(): array
    {
        return [
            'cause' => [static fn (Throwable $e) => new Error(ErrorCodes::UNHANDLEDEXCEPTION, $e)],
            'previous, then cause' => [
                static fn (Throwable $e) => new RuntimeException(
                    'Login failed',
                    0,
                    new Error(ErrorCodes::UNHANDLEDEXCEPTION, $e),
                ),
            ],
        ];
    }

    #[DataProvider('causeWrappers')]
    public function testExtractsSamlStatusFromCause(callable $wrap): void
    {
        $ctx = SamlErrorClassifier::extractContext($wrap(new SamlError(
            'urn:oasis:names:tc:SAML:2.0:status:Responder',
            'urn:oasis:names:tc:SAML:2.0:status:AuthnFailed',
            'Upstream IdP failed',
        )));

        $this->assertSame('UNHANDLEDEXCEPTION', $ctx['tags']['saml.error_code']);
        $this->assertSame('Responder', $ctx['tags']['saml.status'] ?? null);
        $this->assertSame('AuthnFailed', $ctx['tags']['saml.sub_status'] ?? null);
        $this->assertSame('Upstream IdP failed', $ctx['extra']['saml_status_message'] ?? null);
    }

    public function testExtractsAuthSourceFromCause(): void
    {
        $err = new Error(ErrorCodes::UNHANDLEDEXCEPTION, new AuthSource('example-ldap', 'LDAP down'));

        $tags = SamlErrorClassifier::extractContext($err)['tags'];

        $this->assertSame('example-ldap', $tags['saml.authsource'] ?? null);
    }

    public function testExtractsSpEntityIdFromCause(): void
    {
        $err = new Error(ErrorCodes::UNHANDLEDEXCEPTION, new MetadataNotFound('https://sp.example.org/'));

        $tags = SamlErrorClassifier::extractContext($err)['tags'];

        $this->assertSame('https://sp.example.org/', $tags['saml.sp_entity_id'] ?? null);
    }

    public function testScrubsSensitiveParametersOfCause(): void
    {
        $cause = new Error([ErrorCodes::PROCESSASSERTION, 'password' => 'supersecret', 'safe_field' => 'ok']);

        $ctx = SamlErrorClassifier::extractContext(new Error(ErrorCodes::UNHANDLEDEXCEPTION, $cause));

        $this->assertSame(
            ['password' => SamlErrorClassifier::REDACTED, 'safe_field' => 'ok'],
            $ctx['extra']['saml_parameters'] ?? null,
        );
    }

    public function testOuterValuesWinOverThoseOfTheCause(): void
    {
        $cause = new SamlError('cause-status', 'cause-sub-status', 'Cause message');

        $ctx = SamlErrorClassifier::extractContext(new SamlError('outer-status', null, 'Outer message', $cause));

        $this->assertSame('outer-status', $ctx['tags']['saml.status']);
        $this->assertSame('cause-sub-status', $ctx['tags']['saml.sub_status'] ?? null);
        $this->assertSame('Outer message', $ctx['extra']['saml_status_message']);
    }

    public function testFollowsPreviousOfSimpleSamlphpErrorWithoutCause(): void
    {
        $err = new Error(ErrorCodes::UNHANDLEDEXCEPTION);
        // PHP sets it like this when an error is thrown from a finally block
        (new ReflectionProperty(Exception::class, 'previous'))->setValue(
            $err,
            new SamlError('urn:oasis:names:tc:SAML:2.0:status:Responder'),
        );

        $tags = SamlErrorClassifier::extractContext($err)['tags'];

        $this->assertSame('Responder', $tags['saml.status'] ?? null);
    }

    public function testCauseOutsideSimpleSamlphpAddsNothing(): void
    {
        $err = new Error(ErrorCodes::UNHANDLEDEXCEPTION, new RuntimeException('DB connection failed'));

        $this->assertInstanceOf(UnserializableException::class, $err->getCause());
        $this->assertSame([
            'tags' => ['exception.class' => Error::class, 'saml.error_code' => 'UNHANDLEDEXCEPTION'],
            'extra' => [],
        ], SamlErrorClassifier::extractContext($err));
    }

    public function testExtractsAuthSourceAndFallbackQuerySpEntityId(): void
    {
        $err = new AuthSource('example-ldap', 'LDAP down');

        $ctx = SamlErrorClassifier::extractContext($err, '_NOTRACKIDYET_', ['spentityid' => 'https://sp.example.org/']);

        $this->assertSame('AUTHSOURCEERROR', $ctx['tags']['saml.error_code']);
        $this->assertSame('example-ldap', $ctx['tags']['saml.authsource']);
        $this->assertSame('https://sp.example.org/', $ctx['tags']['saml.sp_entity_id']);
        $this->assertArrayNotHasKey('track_id', $ctx['tags']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function idpParameters(): array
    {
        return ['%IDP%' => ['%IDP%'], 'IDP' => ['IDP']];
    }

    #[DataProvider('idpParameters')]
    public function testIdpParameterFillsItsOwnTag(string $parameter): void
    {
        $err = new Error([ErrorCodes::PROCESSASSERTION, $parameter => 'https://idp.example.org/']);

        $tags = SamlErrorClassifier::extractContext($err)['tags'];
        $this->assertSame('https://idp.example.org/', $tags['saml.idp_entity_id'] ?? null);
        $this->assertArrayNotHasKey('saml.sp_entity_id', $tags);

        $tags = SamlErrorClassifier::extractContext($err, null, ['spentityid' => 'https://sp.example.org/'])['tags'];
        $this->assertSame('https://idp.example.org/', $tags['saml.idp_entity_id']);
        $this->assertSame('https://sp.example.org/', $tags['saml.sp_entity_id']);
    }

    public function testTruncatesEveryTagTo200Characters(): void
    {
        $long = str_repeat('ñ', 201);
        $tags = [
            ...SamlErrorClassifier::extractContext(new SamlError($long, $long), $long)['tags'],
            ...SamlErrorClassifier::extractContext(new AuthSource($long, 'LDAP down'))['tags'],
            ...SamlErrorClassifier::extractContext(new Error([$long, '%SP%' => $long, '%IDP%' => $long]))['tags'],
        ];
        unset($tags['exception.class']);

        $this->assertEquals(array_fill_keys([
            'track_id',
            'saml.error_code',
            'saml.sp_entity_id',
            'saml.idp_entity_id',
            'saml.authsource',
            'saml.status',
            'saml.sub_status',
        ], str_repeat('ñ', 200)), $tags);
    }

    public function testTruncatesSpEntityIdFromTheQuery(): void
    {
        $ctx = SamlErrorClassifier::extractContext(
            new RuntimeException('Boom'),
            null,
            ['spentityid' => str_repeat('ñ', 201)],
        );

        $this->assertSame(str_repeat('ñ', 200), $ctx['tags']['saml.sp_entity_id']);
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
}
