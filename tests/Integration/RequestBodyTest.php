<?php

namespace Touch\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Touch\Core\Factories\ServerRequest as ServerRequestFactory;
use Touch\Http\Request;

class RequestBodyTest extends TestCase
{
    #[Test]
    public function nested_json_is_read_as_arrays(): void
    {
        $request = new Request('POST', '/', [], '{"name":"erick","address":{"city":"Lima","tags":["a","b"]}}');

        $this->assertSame(
            ['name' => 'erick', 'address' => ['city' => 'Lima', 'tags' => ['a', 'b']]],
            $request->body(),
        );
        $this->assertSame(['city' => 'Lima', 'tags' => ['a', 'b']], $request->body('address'));
        $this->assertSame('Lima', $request->body('address')['city']);
    }

    #[Test]
    public function json_list_is_returned_as_a_list(): void
    {
        $request = new Request('POST', '/', [], '[{"a":1},{"a":2}]');

        $this->assertSame([['a' => 1], ['a' => 2]], $request->body());
        $this->assertSame([], (new Request('POST', '/', [], '[]'))->body());
    }

    public static function notData(): array
    {
        return [
            'scalar number' => ['5'],
            'scalar string' => ['"str"'],
            'boolean' => ['true'],
            'json null' => ['null'],
            'invalid json' => ['{"a":'],
            'plain text' => ['not json'],
            'empty' => [''],
        ];
    }

    #[Test]
    #[DataProvider('notData')]
    public function body_that_is_not_an_array_gives_empty_data(string $content): void
    {
        $request = new Request('POST', '/', [], $content);

        $this->assertSame([], $request->body());
        $this->assertSame('d', $request->body('a', 'd'));
    }

    #[Test]
    public function explicit_null_is_returned_as_null_not_as_default(): void
    {
        $request = new Request('POST', '/', [], '{"a":null,"b":false,"c":0,"d":""}');

        $this->assertNull($request->body('a', 'default'));
        $this->assertFalse($request->body('b', 'default'));
        $this->assertSame(0, $request->body('c', 'default'));
        $this->assertSame('', $request->body('d', 'default'));
        $this->assertSame('default', $request->body('missing', 'default'));
        $this->assertNull($request->body('missing'));
    }

    #[Test]
    public function parsed_form_body_wins_over_the_raw_body(): void
    {
        $request = (new Request('PUT', '/', [], 'name=raw&b%5Bc%5D=2'))
            ->withParsedBody(['name' => 'erick', 'b' => ['c' => '2']]);

        $this->assertSame(['name' => 'erick', 'b' => ['c' => '2']], $request->body());
        $this->assertSame('erick', $request->body('name'));
        $this->assertSame(['c' => '2'], $request->body('b'));
        $this->assertSame('d', $request->body('missing', 'd'));
    }

    #[Test]
    public function empty_parsed_body_falls_back_to_the_json_body(): void
    {
        $request = (new Request('POST', '/', [], '{"name":"erick"}'))->withParsedBody([]);
        $this->assertSame(['name' => 'erick'], $request->body());

        $request = (new Request('POST', '/', [], '{"name":"erick"}'))->withParsedBody(null);
        $this->assertSame(['name' => 'erick'], $request->body());
    }

    #[Test]
    public function body_does_not_look_at_the_content_type(): void
    {
        $request = new Request('POST', '/', ['Content-Type' => 'application/x-www-form-urlencoded'], '{"a":1}');

        $this->assertSame(['a' => 1], $request->body());
    }

    #[Test]
    public function factory_survives_a_form_php_cannot_parse(): void
    {
        // In the CLI there is no real request, so request_parse_body() throws RequestParseBodyException, as it does
        // for a malformed form on a real server. The factory must turn that into an empty body.
        $backup = [$_SERVER, $_GET, $_COOKIE, $_POST, $_FILES];
        try {
            $_SERVER = array_merge($_SERVER, [
                'REQUEST_METHOD' => 'PUT',
                'REQUEST_URI' => '/hello',
                'HTTP_HOST' => 'localhost',
                'HTTP_CONTENT_TYPE' => 'multipart/form-data',
            ]);
            $_GET = $_COOKIE = $_POST = $_FILES = [];

            $request = ServerRequestFactory::create();
        } finally {
            [$_SERVER, $_GET, $_COOKIE, $_POST, $_FILES] = $backup;
        }

        $this->assertSame('PUT', $request->getMethod());
        $this->assertSame([], $request->body());
        $this->assertSame([], $request->getUploadedFiles());
    }
}
