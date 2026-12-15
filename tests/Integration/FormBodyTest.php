<?php

namespace Touch\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Form bodies, end to end. PHP only fills $_POST and $_FILES by itself for POST, so this needs the real PHP
 * built-in server: request_parse_body() (used for PUT and PATCH) does not work in the CLI.
 */
class FormBodyTest extends TestCase
{
    private const BOUNDARY = 'touchBoundary7MA4YWxk';
    private const STARTUP_SECONDS = 10;

    /** @var resource|null */
    private static $process = null;
    private static int $port = 0;
    private static string $log = '';

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            self::fail("Could not find a free port: {$error}");
        }
        self::$port = (int) parse_url('tcp://' . stream_socket_get_name($socket, false), PHP_URL_PORT);
        fclose($socket);

        self::$log = (string) tempnam(sys_get_temp_dir(), 'touch-server-');
        $docroot = __DIR__ . '/Fixtures/Server';
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:' . self::$port, '-t', $docroot, 'index.php'],
            [
                0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
                1 => ['file', self::$log, 'w'],
                2 => ['file', self::$log, 'a'],
            ],
            $pipes,
            $docroot,
        );
        if ($process === false) {
            self::fail('Could not start the PHP built-in server');
        }
        self::$process = $process;

        $deadline = microtime(true) + self::STARTUP_SECONDS;
        while (!self::accepts()) {
            if (!proc_get_status($process)['running'] || microtime(true) > $deadline) {
                $log = (string) file_get_contents(self::$log);
                self::stopServer();
                self::fail('The PHP built-in server did not accept connections on port ' . self::$port . ": {$log}");
            }
            usleep(50_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::stopServer();
    }

    private static function accepts(): bool
    {
        $connection = @fsockopen('127.0.0.1', self::$port, $errno, $error, 0.2);
        if ($connection === false) {
            return false;
        }
        fclose($connection);
        return true;
    }

    private static function stopServer(): void
    {
        if (self::$process !== null) {
            proc_terminate(self::$process);
            proc_close(self::$process);
            self::$process = null;
        }
        if (self::$log !== '' && is_file(self::$log)) {
            unlink(self::$log);
        }
        self::$log = '';
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, contentType: string, raw: string, json: array<array-key, mixed>}
     */
    private function send(string $method, string $path, array $headers = [], string $content = ''): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $content,
            'ignore_errors' => true,
            'timeout' => 10,
        ]]);
        $raw = file_get_contents('http://127.0.0.1:' . self::$port . $path, false, $context);
        $this->assertIsString($raw, "No response for {$method} {$path}");

        $responseHeaders = http_get_last_response_headers() ?? [];
        $contentType = '';
        foreach ($responseHeaders as $line) {
            if (stripos($line, 'Content-Type:') === 0) {
                $contentType = trim(substr($line, strlen('Content-Type:')));
            }
        }
        $json = json_decode($raw, true);

        return [
            'status' => (int) substr($responseHeaders[0] ?? '', 9, 3),
            'contentType' => $contentType,
            'raw' => $raw,
            'json' => is_array($json) ? $json : [],
        ];
    }

    private function multipart(): string
    {
        $boundary = self::BOUNDARY;

        return "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"title\"\r\n\r\n"
            . "hello\r\n"
            . "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"upload\"; filename=\"notes.txt\"\r\n"
            . "Content-Type: text/plain\r\n\r\n"
            . "file content\r\n"
            . "--{$boundary}--\r\n";
    }

    private function multipartType(): string
    {
        return 'Content-Type: multipart/form-data; boundary=' . self::BOUNDARY;
    }

    public static function methods(): array
    {
        return ['POST' => ['POST'], 'PUT' => ['PUT'], 'PATCH' => ['PATCH']];
    }

    #[Test]
    #[DataProvider('methods')]
    public function urlencoded_form_is_read_as_body(string $method): void
    {
        $response = $this->send(
            $method,
            '/echo',
            ['Content-Type: application/x-www-form-urlencoded'],
            'a=1&b%5Bc%5D=2&name=erick+tucto',
        );

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertSame($method, $response['json']['method']);
        $this->assertSame(['a' => '1', 'b' => ['c' => '2'], 'name' => 'erick tucto'], $response['json']['body']);
        $this->assertSame([], $response['json']['files']);
    }

    #[Test]
    #[DataProvider('methods')]
    public function multipart_form_is_read_as_body_and_files(string $method): void
    {
        $response = $this->send($method, '/echo', [$this->multipartType()], $this->multipart());

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertSame(['title' => 'hello'], $response['json']['body']);
        $this->assertSame(
            ['upload' => ['name' => 'notes.txt', 'size' => 12, 'content' => 'file content']],
            $response['json']['files'],
        );
    }

    #[Test]
    #[DataProvider('methods')]
    public function uploaded_file_can_be_moved(string $method): void
    {
        $target = (string) tempnam(sys_get_temp_dir(), 'touch-upload-');
        try {
            $response = $this->send(
                $method,
                '/move?to=' . rawurlencode($target),
                [$this->multipartType()],
                $this->multipart(),
            );

            $this->assertSame(200, $response['status'], $response['raw']);
            $this->assertSame(['moved' => true, 'content' => 'file content'], $response['json']);
            $this->assertSame('file content', file_get_contents($target));
        } finally {
            if (is_file($target)) {
                unlink($target);
            }
        }
    }

    #[Test]
    public function json_still_works_in_put(): void
    {
        $response = $this->send('PUT', '/echo', ['Content-Type: application/json'], '{"a":1,"b":{"c":[2,3]}}');

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertSame(['a' => 1, 'b' => ['c' => [2, 3]]], $response['json']['body']);
    }

    #[Test]
    public function json_is_read_with_any_content_type_that_is_not_a_form(): void
    {
        // Without a Content-Type, PHP's HTTP client adds the urlencoded one by itself, so the header is set here.
        $response = $this->send('PUT', '/echo', ['Content-Type: text/plain'], '{"a":1}');

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertSame(['a' => 1], $response['json']['body']);
    }

    #[Test]
    public function multipart_without_boundary_gives_an_empty_body_in_put(): void
    {
        $response = $this->send('PUT', '/echo', ['Content-Type: multipart/form-data'], $this->multipart());

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertSame([], $response['json']['body']);
        $this->assertSame([], $response['json']['files']);
    }

    /**
     * PHP mixes `f[name]` and `f` in a single $_FILES entry that Guzzle rejects with a TypeError.
     */
    #[Test]
    #[DataProvider('methods')]
    public function crafted_file_names_only_lose_their_own_field(string $method): void
    {
        $content = '';
        foreach (['f[name]' => 'b.txt', 'f' => 'a.txt', 'ok' => 'c.txt'] as $field => $file) {
            $content .= '--' . self::BOUNDARY . "\r\n"
                . "Content-Disposition: form-data; name=\"{$field}\"; filename=\"{$file}\"\r\n\r\n"
                . "x\r\n";
        }
        $content .= '--' . self::BOUNDARY . "--\r\n";

        $response = $this->send($method, '/echo', [$this->multipartType()], $content);

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertSame(['ok'], array_keys($response['json']['files']));
    }

    #[Test]
    #[DataProvider('methods')]
    public function content_type_is_matched_without_case_and_with_parameters(string $method): void
    {
        $response = $this->send(
            $method,
            '/echo',
            ['Content-Type: Application/X-WWW-Form-Urlencoded; charset=UTF-8'],
            'a=1&b%5Bc%5D=2',
        );

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertSame(['a' => '1', 'b' => ['c' => '2']], $response['json']['body']);

        $response = $this->send(
            $method,
            '/echo',
            ['Content-Type: MULTIPART/Form-Data; charset=UTF-8; boundary=' . self::BOUNDARY],
            $this->multipart(),
        );

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertSame(['title' => 'hello'], $response['json']['body']);
        $this->assertSame('notes.txt', $response['json']['files']['upload']['name']);
    }
}
