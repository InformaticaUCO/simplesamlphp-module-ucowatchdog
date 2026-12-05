<?php

declare(strict_types=1);

namespace Tests\SimpleSAML\Module\ucowatchdog;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;
use SimpleSAML\Module\ucowatchdog\Scrubber;

final class ScrubberTest extends TestCase
{
    /**
     * @return array<string, array{string, bool}>
     */
    public static function keys(): array
    {
        return [
            'password' => ['password', true],
            'passwd' => ['passwd', true],
            'pass' => ['pass', true],
            'secret' => ['secret', true],
            'token' => ['token', true],
            'authorization' => ['authorization', true],
            'cookie' => ['cookie', true],
            'set-cookie' => ['set-cookie', true],
            'samlresponse' => ['samlresponse', true],
            'php_auth_pw' => ['php_auth_pw', true],
            'simplesamlsessionid' => ['simplesamlsessionid', true],
            'simplesamlauthtoken' => ['simplesamlauthtoken', true],
            'state' => ['state', true],
            'authstate' => ['authstate', true],
            'any case' => ['SAMLResponse', true],
            'substring' => ['X-CSRF-Token-Id', true],
            'SimpleSAMLphp placeholder' => ['%PASSWORD%', true],
            'surrounding whitespace' => [" \tPassword\r\n", true],
            'RelayState contains state' => ['RelayState', true],
            'entity ID' => ['%ENTITYID%', false],
            'SAMLRequest' => ['SAMLRequest', false],
            'username' => ['username', false],
            'empty' => ['', false],
        ];
    }


    #[DataProvider('keys')]
    public function testSensitiveKeys(string $key, bool $sensitive): void
    {
        $this->assertSame([$key => $sensitive ? '[Filtered]' : 'value'], $this->scrubContext([$key => 'value']));
    }


    public function testScrubsNestedSensitiveKeys(): void
    {
        $this->assertSame([
            'Authorization' => '[Filtered]',
            'Cookie' => '[Filtered]',
            'tokens' => '[Filtered]',
            'nested' => [
                'user_password' => '[Filtered]',
                'safe_field' => 'ok',
                'list' => ['first', ['secret' => '[Filtered]', 'count' => 3]],
            ],
        ], $this->scrubContext([
            'Authorization' => 'Bearer xyz',
            'Cookie' => 'SimpleSAMLSessionID=123',
            'tokens' => ['a', 'b'],
            'nested' => [
                'user_password' => 'secret',
                'safe_field' => 'ok',
                'list' => ['first', ['secret' => 'xyz', 'count' => 3]],
            ],
        ]));
    }


    public function testRequestBodyKeepsOnlyAllowListedValues(): void
    {
        $this->assertSame([
            'url' => 'https://idp.example.org/sso?SAMLRequest=abc&RelayState=xyz',
            'query_string' => 'SAMLRequest=abc&RelayState=xyz',
            'data' => [
                'username' => 'jdoe',
                'password' => '[Filtered]',
                'otp' => '[Filtered]',
                'AuthState' => '[Filtered]',
                'SAMLRequest' => 'fZJNb',
                'RelayState' => 'xyz',
                'username2' => '[Filtered]',
                'nested' => '[Filtered]',
                0 => '[Filtered]',
            ],
        ], $this->scrubRequest([
            'url' => 'https://idp.example.org/sso?SAMLRequest=abc&RelayState=xyz',
            'query_string' => 'SAMLRequest=abc&RelayState=xyz',
            'data' => [
                'username' => 'jdoe',
                'password' => 'hunter2',
                'otp' => '123456',
                'AuthState' => '_123',
                'SAMLRequest' => 'fZJNb',
                'RelayState' => 'xyz',
                'username2' => 'jdoe',
                'nested' => ['username' => 'jdoe'],
                0 => 'hunter2',
            ],
        ]));
    }


    public function testAllowListedBodyFieldThatIsNotAStringIsReplaced(): void
    {
        $this->assertSame(
            ['data' => ['username' => '[Filtered]', 'RelayState' => '[Filtered]']],
            $this->scrubRequest(['data' => ['username' => ['jdoe'], 'RelayState' => 1]]),
        );
    }


    /**
     * @return array<string, array{mixed, mixed}>
     */
    public static function bodiesWithoutFields(): array
    {
        return [
            'string' => ['otp=123456', '[Filtered]'],
            'empty string' => ['', '[Filtered]'],
            'number' => [123456, '[Filtered]'],
            'false' => [false, '[Filtered]'],
            'empty array' => [[], []],
            'null' => [null, null],
        ];
    }


    #[DataProvider('bodiesWithoutFields')]
    public function testRequestBodyWithoutFields(mixed $body, mixed $expected): void
    {
        $this->assertSame(['data' => $expected], $this->scrubRequest(['data' => $body]));
    }


    public function testScrubsHeaders(): void
    {
        $this->assertSame(
            ['headers' => ['Host' => ['idp.example.org'], 'Authorization' => '[Filtered]', 'Cookie' => '[Filtered]']],
            $this->scrubRequest(['headers' => [
                'Host' => ['idp.example.org'],
                'Authorization' => ['Bearer xyz'],
                'Cookie' => ['SimpleSAMLSessionID=123'],
            ]]),
        );
    }


    public function testHeadersThatAreNotAnArrayAreKeptAndTheRestIsScrubbed(): void
    {
        $this->assertSame(
            ['headers' => 'Host: idp.example.org', 'data' => '[Filtered]', 'cookies' => []],
            $this->scrubRequest(['headers' => 'Host: idp.example.org', 'data' => 'otp=123456', 'cookies' => 'a=b']),
        );
    }


    public function testEmptiesCookies(): void
    {
        $this->assertSame(
            ['cookies' => []],
            $this->scrubRequest(['cookies' => ['SimpleSAMLSessionID' => '123', 'lang' => 'en']]),
        );
    }


    public function testAbsentRequestFieldsAreNotAdded(): void
    {
        $this->assertSame(['method' => 'GET'], $this->scrubRequest(['method' => 'GET']));
    }


    public function testEventWithoutRequestIsReturnedUnchanged(): void
    {
        $event = Event::createEvent();
        $event->setMessage('Boom');
        $before = clone $event;

        $this->assertSame($event, Scrubber::scrubEvent($event));
        $this->assertEquals($before, $event);
    }


    public function testDropsTheVariablesOfEveryFrameAndKeepsTheRest(): void
    {
        $event = Event::createEvent();
        $event->setStacktrace($this->stacktrace());
        $event->setExceptions([
            new ExceptionDataBag(new RuntimeException('Outer'), $this->stacktrace()),
            new ExceptionDataBag(new RuntimeException('Without stack trace')),
            new ExceptionDataBag(new RuntimeException('Cause'), $this->stacktrace()),
        ]);

        Scrubber::scrubEvent($event);

        $withoutVars = new Stacktrace([new Frame('login', 'a.php', 1), new Frame('bind', 'b.php', 2)]);
        $this->assertEquals($withoutVars, $event->getStacktrace());
        $this->assertEquals(
            [$withoutVars, null, $withoutVars],
            array_map(static fn (ExceptionDataBag $e): ?Stacktrace => $e->getStacktrace(), $event->getExceptions()),
        );
    }


    /**
     * @return array<string, array{string, string}>
     */
    public static function exceptionMessages(): array
    {
        return [
            'sensitive parameter' => [
                '{"errorCode":"PROCESSASSERTION","password":"hunter2"}',
                '{"errorCode":"PROCESSASSERTION","password":"[Filtered]"}',
            ],
            'nested sensitive parameter' => [
                '{"errorCode":"X","a":{"%TOKEN%":"xyz","b":1}}',
                '{"errorCode":"X","a":{"%TOKEN%":"[Filtered]","b":1}}',
            ],
            'nothing to filter keeps its format' => [
                '{ "errorCode": "METADATANOTFOUND", "%ENTITYID%": "https://sp.example.org/é" }',
                '{ "errorCode": "METADATANOTFOUND", "%ENTITYID%": "https://sp.example.org/é" }',
            ],
            'text' => ['The password is not valid', 'The password is not valid'],
            'number' => ['42', '42'],
            'empty' => ['', ''],
        ];
    }


    #[DataProvider('exceptionMessages')]
    public function testScrubsExceptionMessagesMadeOfParameters(string $message, string $expected): void
    {
        $event = Event::createEvent();
        $event->setExceptions([new ExceptionDataBag(new RuntimeException($message))]);

        $this->assertSame($expected, Scrubber::scrubEvent($event)->getExceptions()[0]->getValue());
    }


    private function stacktrace(): Stacktrace
    {
        return new Stacktrace([
            new Frame('login', 'a.php', 1, vars: ['username' => 'jdoe', 'password' => 'hunter2']),
            new Frame('bind', 'b.php', 2, vars: ['param0' => 'hunter2']),
        ]);
    }


    /**
     * @param array<mixed> $context
     *
     * @return array<mixed>
     */
    private function scrubContext(array $context): array
    {
        $event = Event::createEvent();
        $event->setContext('saml', ['saml_parameters' => $context]);

        $scrubbed = Scrubber::scrubEvent($event)->getContexts()['saml']['saml_parameters'];
        $this->assertIsArray($scrubbed);

        return $scrubbed;
    }


    /**
     * @param array<string, mixed> $request
     *
     * @return array<string, mixed>
     */
    private function scrubRequest(array $request): array
    {
        $event = Event::createEvent();
        $event->setRequest($request);

        return Scrubber::scrubEvent($event)->getRequest();
    }
}
