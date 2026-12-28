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

    private static BuiltInServer $server;

    public static function setUpBeforeClass(): void
    {
        self::$server = BuiltInServer::start(__DIR__ . '/Fixtures/Server');
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, contentType: string, raw: string, json: array<array-key, mixed>}
     */
    private function send(string $method, string $path, array $headers = [], string $content = ''): array
    {
        $response = self::$server->request($method, $path, $headers, $content);

        return [
            'status' => $response->status,
            'contentType' => $response->header('Content-Type'),
            'raw' => $response->body,
            'json' => $response->json(),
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
    public function malformed_json_answers_400(): void
    {
        $response = $this->send('PUT', '/echo', ['Content-Type: application/json'], '{"a":');

        $this->assertSame(400, $response['status'], $response['raw']);
        $this->assertSame('application/problem+json', $response['contentType']);
        $this->assertSame('The JSON body is malformed: Syntax error', $response['json']['detail']);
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
