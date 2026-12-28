<?php

namespace Touch\Tests\Integration;

use JsonException;
use League\Route\Http\Exception\BadRequestException;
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

    public static function jsonTypes(): array
    {
        return [
            'json' => ['application/json'],
            'with charset' => ['application/json; charset=utf-8'],
            'with spaces' => [' application/json ; charset=utf-8'],
            'upper case' => ['APPLICATION/JSON'],
            'problem+json' => ['application/problem+json'],
            'merge-patch+json' => ['application/merge-patch+json'],
            'vendor' => ['application/vnd.api+json'],
        ];
    }

    private static function typed(string $type, string $content): Request
    {
        return new Request('POST', '/', ['Content-Type' => $type], $content);
    }

    /** @param callable(): mixed $read */
    private function assertMalformed(callable $read): BadRequestException
    {
        try {
            $read();
        } catch (BadRequestException $exception) {
            $this->assertSame(400, $exception->getStatusCode());
            $this->assertStringStartsWith('The JSON body is malformed: ', $exception->getMessage());
            $this->assertInstanceOf(JsonException::class, $exception->getPrevious());

            return $exception;
        }
        self::fail('The body was read');
    }

    #[Test]
    #[DataProvider('jsonTypes')]
    public function malformed_json_throws_when_the_content_type_says_json(string $type): void
    {
        $request = self::typed($type, '{"a":');

        $this->assertMalformed(fn() => $request->body());
        $this->assertMalformed(fn() => $request->body('a', 'd'));
        $this->assertMalformed(fn() => $request->validate(['a' => ['required']]));
    }

    public static function undecodableJson(): array
    {
        return [
            'invalid UTF-8' => ["{\"a\":\"\xff\"}", 'UTF-8'],
            'byte order mark' => ["\xEF\xBB\xBF{}", 'Syntax error'],
            'vertical tab is not JSON whitespace' => ["\x0B", 'Control character'],
        ];
    }

    #[Test]
    #[DataProvider('undecodableJson')]
    public function json_that_cannot_be_decoded_throws(string $content, string $reason): void
    {
        $exception = $this->assertMalformed(fn() => self::typed('application/json', $content)->body());

        $this->assertStringContainsString($reason, $exception->getMessage());
    }

    #[Test]
    public function json_nesting_is_limited_by_the_default_depth_of_php(): void
    {
        // With the default depth of 512, PHP accepts 511 nested arrays.
        $nested = fn(int $levels): string => str_repeat('[', $levels) . '1' . str_repeat(']', $levels);
        $data = self::typed('application/json', $nested(511))->body();

        for ($level = 1; $level < 511; $level++) {
            $data = $data[0];
        }
        $this->assertSame([1], $data);

        $exception = $this->assertMalformed(fn() => self::typed('application/json', $nested(512))->body());
        $this->assertStringContainsString('depth', $exception->getMessage());
    }

    #[Test]
    public function two_content_type_headers_are_not_a_json_type(): void
    {
        $request = self::typed('application/json', '{"a":')->withAddedHeader('Content-Type', 'text/plain');

        $this->assertSame(['application/json', 'text/plain'], $request->getHeader('Content-Type'));
        $this->assertSame([], $request->body());
    }

    #[Test]
    public function the_message_holds_nothing_of_the_body(): void
    {
        $exception = $this->assertMalformed(fn() => self::typed('application/json', '{"secret":')->body());

        $this->assertStringNotContainsString('secret', $exception->getMessage());
    }

    public static function emptyJson(): array
    {
        return [
            'empty' => [''],
            'whitespace' => [" \n\t\r"],
            'scalar number' => ['5'],
            'scalar string' => ['"x"'],
            'boolean' => ['true'],
            'json null' => ['null'],
        ];
    }

    #[Test]
    #[DataProvider('emptyJson')]
    public function blank_or_scalar_json_gives_empty_data(string $content): void
    {
        $request = self::typed('application/json', $content);

        $this->assertSame([], $request->body());
        $this->assertSame('d', $request->body('a', 'd'));
    }

    public static function otherTypes(): array
    {
        return [
            'jsonp' => ['application/jsonp'],
            'json-seq' => ['application/json-seq'],
            'x-json' => ['application/x-json'],
            'text/json' => ['text/json'],
            'text/plain' => ['text/plain'],
            'suffix outside application' => ['text/vnd.a+json'],
            'suffix alone' => ['application/+json'],
            'json in a parameter' => ['text/plain; type=application/json'],
        ];
    }

    #[Test]
    #[DataProvider('otherTypes')]
    public function malformed_json_gives_empty_data_with_another_content_type(string $type): void
    {
        $this->assertSame([], self::typed($type, '{"a":')->body());
    }

    #[Test]
    public function parsed_body_wins_over_malformed_json(): void
    {
        $request = self::typed('application/json', '{"a":')->withParsedBody(['a' => '1']);

        $this->assertSame(['a' => '1'], $request->body());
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
