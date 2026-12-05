<?php

declare(strict_types=1);

namespace SimpleSAML\Test\Module\ucowatchdog;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Uses PHP's built-in server: on the CLI SimpleSAML\Logger never holds lines back waiting for the session.
 */
final class WebRequestTest extends TestCase
{
    private const array LOGGED_ERROR = [
        'message' => 'early real error',
        'exceptions' => [],
        'breadcrumbs' => ['early notice'],
    ];


    /** @var resource */
    private static $server;

    private static string $address;

    private static string $sessionDir;


    public static function setUpBeforeClass(): void
    {
        self::$sessionDir = sys_get_temp_dir() . '/ucowatchdog-test-' . bin2hex(random_bytes(6));
        mkdir(self::$sessionDir);

        // The port may be taken between choosing it and starting the server
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if (self::startServer()) {
                return;
            }
        }

        self::fail('The built-in server did not start');
    }


    public static function tearDownAfterClass(): void
    {
        self::stopServer();
        array_map('unlink', glob(self::$sessionDir . '/*') ?: []);
        rmdir(self::$sessionDir);
    }


    /**
     * @return array<string, array{string, list<array<string, mixed>>}>
     */
    public static function uncaughtExceptions(): array
    {
        return [
            'reported' => ['', [
                self::LOGGED_ERROR,
                [
                    'message' => null,
                    'exceptions' => ['RuntimeException'],
                    'breadcrumbs' => ['early notice', 'early real error'],
                ],
            ]],
            'ignored' => ['ignored=1', [self::LOGGED_ERROR]],
        ];
    }

    /**
     * @param list<array<string, mixed>> $expected
     */
    #[DataProvider('uncaughtExceptions')]
    public function testEventsDoNotDependOnTheSessionBeingLoaded(string $query, array $expected): void
    {
        $this->assertSame($expected, $this->request($query . '&session=1'), 'Session already loaded');
        $this->assertSame($expected, $this->request($query), 'Session not loaded');
    }


    /**
     * @return list<mixed> the events sent during the request
     */
    private function request(string $query): array
    {
        $body = file_get_contents(
            'http://' . self::$address . '/?' . $query,
            false,
            stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]),
        );
        $this->assertIsString($body);

        return array_map(
            static fn (string $line): mixed => json_decode($line, true) ?? $line,
            $body === '' ? [] : explode("\n", rtrim($body, "\n")),
        );
    }


    private static function startServer(): bool
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        self::$address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        $server = proc_open(
            [
                PHP_BINARY,
                '-d',
                'session.save_path=' . self::$sessionDir,
                '-S',
                self::$address,
                __DIR__ . '/../fixtures/uncaught-exception-in-web-request.php',
            ],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($server);
        self::$server = $server;

        for ($deadline = microtime(true) + 10; microtime(true) < $deadline; usleep(20_000)) {
            if (!proc_get_status($server)['running']) {
                break;
            }
            $connection = @stream_socket_client('tcp://' . self::$address, timeout: 1);
            if ($connection !== false) {
                fclose($connection);

                return true;
            }
        }
        self::stopServer();

        return false;
    }


    private static function stopServer(): void
    {
        proc_terminate(self::$server);
        proc_close(self::$server);
    }
}
