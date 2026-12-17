<?php

namespace Touch\Tests\Integration;

use Closure;
use GuzzleHttp\Psr7\UploadedFile;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Touch\Http\Request;

class RequestCopiesTest extends TestCase
{
    private function request(): Request
    {
        return (new Request('POST', 'http://example.com/path?x=1', ['X-A' => 'a'], 'body'))
            ->withAttribute('k', 'v');
    }

    /**
     * Every with*() of the request: how it changes it, how to read what it changed and what it should read afterwards.
     *
     * @return array<string, array{Closure(Request): Request, Closure(Request): mixed, mixed}>
     */
    public static function copies(): array
    {
        $file = new UploadedFile(Utils::streamFor('data'), 4, UPLOAD_ERR_OK, 'a.txt');

        return [
            'withUploadedFiles' => [
                fn(Request $r) => $r->withUploadedFiles(['avatar' => $file]),
                fn(Request $r) => $r->getUploadedFiles(),
                ['avatar' => $file],
            ],
            'withCookieParams' => [
                fn(Request $r) => $r->withCookieParams(['c' => '1']),
                fn(Request $r) => $r->getCookieParams(),
                ['c' => '1'],
            ],
            'withQueryParams' => [
                fn(Request $r) => $r->withQueryParams(['page' => '2']),
                fn(Request $r) => $r->getQueryParams(),
                ['page' => '2'],
            ],
            'withParsedBody' => [
                fn(Request $r) => $r->withParsedBody(['a' => '1']),
                fn(Request $r) => $r->getParsedBody(),
                ['a' => '1'],
            ],
            'withAttribute' => [
                fn(Request $r) => $r->withAttribute('other', 'x'),
                fn(Request $r) => $r->getAttributes(),
                ['k' => 'v', 'other' => 'x'],
            ],
            'withoutAttribute' => [
                fn(Request $r) => $r->withoutAttribute('k'),
                fn(Request $r) => $r->getAttributes(),
                [],
            ],
            'withRequestTarget' => [
                fn(Request $r) => $r->withRequestTarget('/other'),
                fn(Request $r) => $r->getRequestTarget(),
                '/other',
            ],
            'withMethod' => [
                fn(Request $r) => $r->withMethod('PUT'),
                fn(Request $r) => $r->getMethod(),
                'PUT',
            ],
            'withUri' => [
                fn(Request $r) => $r->withUri(new Uri('http://other.example/new')),
                fn(Request $r) => (string) $r->getUri(),
                'http://other.example/new',
            ],
            'withProtocolVersion' => [
                fn(Request $r) => $r->withProtocolVersion('1.0'),
                fn(Request $r) => $r->getProtocolVersion(),
                '1.0',
            ],
            'withHeader' => [
                fn(Request $r) => $r->withHeader('X-A', 'b'),
                fn(Request $r) => $r->getHeaderLine('X-A'),
                'b',
            ],
            'withAddedHeader' => [
                fn(Request $r) => $r->withAddedHeader('X-A', 'b'),
                fn(Request $r) => $r->getHeaderLine('X-A'),
                'a, b',
            ],
            'withoutHeader' => [
                fn(Request $r) => $r->withoutHeader('X-A'),
                fn(Request $r) => $r->hasHeader('X-A'),
                false,
            ],
            'withBody' => [
                fn(Request $r) => $r->withBody(Utils::streamFor('other')),
                fn(Request $r) => (string) $r->getBody(),
                'other',
            ],
        ];
    }

    #[Test]
    #[DataProvider('copies')]
    public function a_with_method_gives_another_request_and_leaves_the_original_as_it_was(
        Closure $with,
        Closure $read,
        mixed $expected,
    ): void {
        $original = $this->request();
        $before = $read($original);
        $this->assertNotSame($expected, $before, 'The case has to change something');

        $copy = $with($original);

        $this->assertInstanceOf(Request::class, $copy);
        $this->assertNotSame($original, $copy);
        $this->assertSame($expected, $read($copy));
        $this->assertSame($before, $read($original));
    }

    /**
     * The copies were Requests before too, because Guzzle clones `$this`: what changed is the declared return type, the
     * one that psalm, the IDE and PHP go by. A with*() that Guzzle adds in a new version shows up here.
     */
    #[Test]
    public function every_with_method_declares_that_it_returns_a_request(): void
    {
        $withMethods = array_values(array_filter(
            (new ReflectionClass(Request::class))->getMethods(ReflectionMethod::IS_PUBLIC),
            fn(ReflectionMethod $method): bool => str_starts_with($method->getName(), 'with'),
        ));
        $notStatic = [];
        foreach ($withMethods as $method) {
            $type = $method->getReturnType();
            if (
                $method->getDeclaringClass()->getName() !== Request::class
                || !$type instanceof ReflectionNamedType
                || $type->getName() !== 'static'
            ) {
                $notStatic[] = $method->getName();
            }
        }

        $this->assertSame([], $notStatic, 'Override these in Request with a static return type');
        $this->assertEqualsCanonicalizing(
            array_keys(self::copies()),
            array_map(fn(ReflectionMethod $method): string => $method->getName(), $withMethods),
            'copies() has to have a case for every with*() of Request',
        );
    }

    #[Test]
    public function a_chain_of_with_methods_keeps_the_methods_of_request(): void
    {
        $request = (new Request('POST', '/', [], '{"name":"erick"}'))
            ->withAttribute('k', 'v')
            ->withHeader('X-A', 'a')
            ->withQueryParams(['page' => '2'])
            ->withMethod('PUT');

        $this->assertSame('erick', $request->body('name'));
        $this->assertSame('2', $request->query('page'));
        $this->assertSame(['name' => 'erick'], $request->validate(['name' => ['required']]));
    }
}
