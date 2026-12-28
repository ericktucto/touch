<?php

namespace Touch\Tests\Integration;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;

/**
 * How the response reaches the client, end to end. What the emitter sends depends on PHP's output buffering and on
 * what happened before it, so each case runs against the real PHP built-in server: with and without
 * output_buffering, and with a low memory_limit to stream a large file.
 */
class ResponseEmitterTest extends TestCase
{
    private const string JSON = '{"ok":true}';
    private const int LARGE_FILE_SIZE = 40 * 1024 * 1024;
    private const array BUFFERING = ['unbuffered' => 'output_buffering=0', 'buffered' => 'output_buffering=4096'];

    /** @var array<string, BuiltInServer> */
    private static array $servers = [];

    public static function setUpBeforeClass(): void
    {
        $docroot = __DIR__ . '/Fixtures/Emitter';
        foreach (self::BUFFERING as $name => $option) {
            self::$servers[$name] = BuiltInServer::start($docroot, [$option]);
        }
        self::$servers['limited'] = BuiltInServer::start($docroot, ['output_buffering=0', 'memory_limit=16M']);
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$servers as $server) {
            $server->stop();
        }
        self::$servers = [];
    }

    /** @return Generator<string, array{string}> */
    public static function servers(): Generator
    {
        foreach (array_keys(self::BUFFERING) as $name) {
            yield $name => [$name];
        }
    }

    /** @return Generator<string, array{string, int}> */
    public static function statusesWithoutBody(): Generator
    {
        foreach (array_keys(self::BUFFERING) as $name) {
            foreach ([204, 304] as $status) {
                yield "{$status} {$name}" => [$name, $status];
            }
        }
    }

    #[Test]
    #[DataProvider('servers')]
    public function json_response_goes_out_with_its_length(string $server): void
    {
        $response = self::$servers[$server]->request('GET', '/json');

        $this->assertSame(200, $response->status);
        $this->assertContains('Content-Type: application/json', $response->lines);
        $this->assertSame((string) strlen(self::JSON), $response->header('Content-Length'));
        $this->assertSame(self::JSON, $response->body);
    }

    #[Test]
    #[DataProvider('servers')]
    public function cookies_of_php_are_kept_next_to_the_ones_of_the_response(string $server): void
    {
        $response = self::$servers[$server]->request('GET', '/cookies');

        $this->assertSame(
            ['from_php=one', 'from_response_a=two', 'from_response_b=three'],
            $response->headerValues('Set-Cookie'),
        );
    }

    #[Test]
    #[DataProvider('servers')]
    public function a_header_of_the_response_replaces_the_one_php_had_and_keeps_all_its_values(string $server): void
    {
        $response = self::$servers[$server]->request('GET', '/headers');

        $this->assertSame(['response'], $response->headerValues('X-Foo'));
        $this->assertSame(['one', 'two'], $response->headerValues('X-Multi'));
    }

    #[Test]
    #[DataProvider('statusesWithoutBody')]
    public function a_response_that_cannot_have_a_body_goes_out_without_body_and_length(
        string $server,
        int $status,
    ): void {
        $response = self::$servers[$server]->request('GET', "/status/{$status}");

        $this->assertSame($status, $response->status);
        $this->assertFalse($response->hasHeader('Content-Length'));
        $this->assertSame('', $response->body);
    }

    #[Test]
    #[DataProvider('servers')]
    public function location_does_not_turn_the_status_into_302(string $server): void
    {
        $response = self::$servers[$server]->request('GET', '/redirect');

        $this->assertSame(301, $response->status);
        $this->assertSame('/json', $response->header('Location'));
    }

    /** PHP makes it a 302 when Location is sent after any status that is not a 3xx or a 201. */
    #[Test]
    #[DataProvider('servers')]
    public function location_does_not_change_a_status_that_is_not_a_redirect(string $server): void
    {
        $response = self::$servers[$server]->request('GET', '/accepted');

        $this->assertSame(202, $response->status);
        $this->assertSame('/json', $response->header('Location'));
    }

    #[Test]
    #[DataProvider('servers')]
    public function the_reason_phrase_of_the_response_is_sent(string $server): void
    {
        $response = self::$servers[$server]->request('GET', '/status/299');

        $this->assertSame(299, $response->status);
        $this->assertSame('Custom', $response->reason);
        $this->assertSame('body', $response->body);
    }

    #[Test]
    public function output_in_a_buffer_goes_before_the_body_and_the_length_is_left_out(): void
    {
        $response = self::$servers['buffered']->request('GET', '/dump');

        $this->assertSame(200, $response->status);
        $this->assertFalse($response->hasHeader('Content-Length'));
        $this->assertSame('DUMP ' . self::JSON, $response->body);
    }

    #[Test]
    public function the_length_of_the_response_is_dropped_when_output_in_a_buffer_goes_before_the_body(): void
    {
        $response = self::$servers['buffered']->request('GET', '/dump-with-length');

        $this->assertSame(200, $response->status);
        $this->assertFalse($response->hasHeader('Content-Length'));
        $this->assertSame('DUMP ' . self::JSON, $response->body);
    }

    #[Test]
    public function output_that_already_started_does_not_stop_the_body_and_is_logged(): void
    {
        $server = self::$servers['unbuffered'];
        $response = $server->request('GET', '/dump');

        $this->assertSame('DUMP ' . self::JSON, $response->body);
        $this->assertStringContainsString('output started in ' . $this->echoLocation(), $server->log());
        $this->assertStringNotContainsString('Fatal error', $server->log());
    }

    #[Test]
    #[RequiresPhpExtension('zlib')]
    public function a_compressing_handler_does_not_get_a_length_that_cuts_the_body(): void
    {
        $response = self::$servers['buffered']->request('GET', '/gzip', ['Accept-Encoding: gzip']);

        $this->assertSame(200, $response->status);
        $this->assertSame('gzip', $response->header('Content-Encoding'));
        $this->assertFalse($response->hasHeader('Content-Length'));
        $this->assertSame(self::JSON, gzdecode($response->body));
    }

    /** @return array<string, array{string}> */
    public static function largeFileRoutes(): array
    {
        return ['a stream' => ['/file'], 'Response::download()' => ['/download']];
    }

    #[Test]
    #[DataProvider('largeFileRoutes')]
    public function a_large_file_is_sent_whole_without_loading_it_into_memory(string $route): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'touch-large-');
        try {
            $file = fopen($path, 'wb');
            $this->assertIsResource($file);
            ftruncate($file, self::LARGE_FILE_SIZE);
            fclose($file);

            $response = self::$servers['limited']->request('GET', $route . '?path=' . rawurlencode($path));

            $this->assertSame(200, $response->status);
            $this->assertSame((string) self::LARGE_FILE_SIZE, $response->header('Content-Length'));
            $this->assertSame(self::LARGE_FILE_SIZE, strlen($response->body));
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    #[Test]
    #[DataProvider('servers')]
    public function no_content_goes_out_without_content_type(string $server): void
    {
        $response = self::$servers[$server]->request('GET', '/no-content');

        $this->assertSame(204, $response->status);
        $this->assertFalse($response->hasHeader('Content-Type'));
        $this->assertFalse($response->hasHeader('Content-Length'));
        $this->assertSame('', $response->body);
    }

    #[Test]
    #[DataProvider('servers')]
    public function created_without_data_goes_out_with_its_location_and_no_content_type(string $server): void
    {
        $response = self::$servers[$server]->request('GET', '/created');

        $this->assertSame(201, $response->status);
        $this->assertSame('/json', $response->header('Location'));
        $this->assertFalse($response->hasHeader('Content-Type'));
        $this->assertSame('0', $response->header('Content-Length'));
        $this->assertSame('', $response->body);
    }

    #[Test]
    #[DataProvider('servers')]
    public function a_body_of_unknown_size_is_sent_whole_without_length(string $server): void
    {
        $response = self::$servers[$server]->request('GET', '/unknown-size');

        $this->assertSame(200, $response->status);
        $this->assertFalse($response->hasHeader('Content-Length'));
        $this->assertSame('one two three', $response->body);
    }

    #[Test]
    #[DataProvider('servers')]
    public function a_body_that_cannot_be_rewound_is_sent_whole_without_length(string $server): void
    {
        $response = self::$servers[$server]->request('GET', '/pipe');

        $this->assertSame(200, $response->status);
        $this->assertFalse($response->hasHeader('Content-Length'));
        $this->assertSame('hello world', $response->body);
    }

    #[Test]
    #[DataProvider('servers')]
    public function head_gets_the_length_of_get_and_no_body(string $server): void
    {
        $get = self::$servers[$server]->request('GET', '/json');
        $head = self::$servers[$server]->request('HEAD', '/json');

        $this->assertSame(200, $head->status);
        $this->assertSame($get->header('Content-Length'), $head->header('Content-Length'));
        $this->assertSame('', $head->body);
    }

    #[Test]
    #[DataProvider('servers')]
    public function head_does_not_read_the_body(string $server): void
    {
        $head = self::$servers[$server]->request('HEAD', '/tracked');

        $this->assertSame(200, $head->status);
        $this->assertSame('', $head->body);
        $this->assertStringNotContainsString('The body was read', self::$servers[$server]->log());

        self::$servers[$server]->request('GET', '/tracked');

        $this->assertStringContainsString('The body was read', self::$servers[$server]->log());
    }

    /** The file and line of the echo that /dump does in the fixture. */
    private function echoLocation(): string
    {
        $file = (string) realpath(__DIR__ . '/Fixtures/Emitter/index.php');
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($lines);
        $echo = array_find_key($lines, fn(string $line): bool => str_contains($line, "echo 'DUMP '"));
        $this->assertNotNull($echo, 'The fixture has no echo');

        return $file . ':' . ($echo + 1);
    }
}
