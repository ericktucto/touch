<?php

namespace Touch\Tests\Plugin\Clockwork;

use Clockwork\Request\Request;
use Clockwork\Storage\Search;
use Clockwork\Storage\StorageInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Touch\Plugin\Clockwork\PasswordHidingStorage;

class PasswordHidingStorageTest extends TestCase
{
    /** A storage that records every call and answers with the name of the method. */
    private function spy(): StorageInterface
    {
        return new class implements StorageInterface {
            /** @var list<array{string, array<int, mixed>}> */
            public array $calls = [];

            public function all(?Search $search = null): string
            {
                return $this->called(__FUNCTION__, func_get_args());
            }

            public function find($id): string
            {
                return $this->called(__FUNCTION__, func_get_args());
            }

            public function latest(?Search $search = null): string
            {
                return $this->called(__FUNCTION__, func_get_args());
            }

            public function previous($id, $count = null, ?Search $search = null): string
            {
                return $this->called(__FUNCTION__, func_get_args());
            }

            public function next($id, $count = null, ?Search $search = null): string
            {
                return $this->called(__FUNCTION__, func_get_args());
            }

            public function store(Request $request): string
            {
                return $this->called(__FUNCTION__, func_get_args());
            }

            public function update(Request $request): string
            {
                return $this->called(__FUNCTION__, func_get_args());
            }

            public function cleanup(): string
            {
                return $this->called(__FUNCTION__, func_get_args());
            }

            /** @param array<int, mixed> $arguments */
            private function called(string $method, array $arguments): string
            {
                $this->calls[] = [$method, $arguments];
                return $method;
            }
        };
    }

    /** @return array<string, array{string}> */
    public static function writes(): array
    {
        return ['store' => ['store'], 'update' => ['update']];
    }

    #[Test]
    #[DataProvider('writes')]
    public function it_hides_the_passwords_before_saving(string $method): void
    {
        $data = [
            'password' => 'a',
            'Password' => 'b',
            'user' => ['password' => 'c', 'name' => 'ana'],
            'passphrase' => 'd',
            'list' => [['pass' => 'e'], 'kept'],
        ];
        $hidden = [
            'password' => '*removed*',
            'Password' => '*removed*',
            'user' => ['password' => '*removed*', 'name' => 'ana'],
            'passphrase' => '*removed*',
            'list' => [['pass' => '*removed*'], 'kept'],
        ];
        $request = new Request();
        $request->getData = $request->postData = $request->sessionData = $request->cookies = $data;
        $request->requestData = ['a' => ['b' => $data]];
        $request->headers = ['Authorization' => ['Basic abc']];
        $spy = $this->spy();

        $this->assertSame($method, (new PasswordHidingStorage($spy))->{$method}($request));

        $this->assertSame([[$method, [$request]]], $spy->calls);
        $this->assertSame($hidden, $request->getData);
        $this->assertSame($hidden, $request->postData);
        $this->assertSame($hidden, $request->sessionData);
        $this->assertSame($hidden, $request->cookies);
        $this->assertSame(['a' => ['b' => $hidden]], $request->requestData);
        $this->assertSame(['Authorization' => ['Basic abc']], $request->headers);
    }

    /** @return array<string, array{string, string, mixed}> */
    public static function bodies(): array
    {
        $form = ['email' => 'a', 'password' => '*removed*'];

        return [
            'a form, as the PSR-7 request names the header' => ['Content-type', 'email=a&password=x', $form],
            'a form with a charset' => ['Content-Type', 'email=a&password=x', $form],
            'a form without content type' => ['X-Other', 'email=a&password=x', '*removed*'],
            'an empty form' => ['Content-Type', '', ''],
        ];
    }

    #[Test]
    #[DataProvider('bodies')]
    public function a_string_body_is_only_parsed_if_it_is_a_form(string $header, string $body, mixed $saved): void
    {
        $request = new Request();
        $request->headers = [$header => ['Application/X-WWW-Form-Urlencoded; charset=UTF-8']];
        $request->requestData = $body;

        (new PasswordHidingStorage($this->spy()))->store($request);

        $this->assertSame($saved, $request->requestData);
    }

    /** @return array<string, array{string, string}> */
    public static function otherBodies(): array
    {
        return [
            'text with a password' => ['my PassWord is x', '*removed*'],
            'text without one' => ['<user name="ana"/>', '<user name="ana"/>'],
            'empty' => ['', ''],
        ];
    }

    #[Test]
    #[DataProvider('otherBodies')]
    public function any_other_string_body_is_hidden_as_a_whole_if_it_mentions_a_password(
        string $body,
        string $saved,
    ): void {
        $request = new Request();
        $request->headers = ['Content-Type' => ['text/plain']];
        $request->requestData = $body;

        (new PasswordHidingStorage($this->spy()))->store($request);

        $this->assertSame($saved, $request->requestData);
    }

    #[Test]
    public function it_hides_the_passwords_of_the_uri_and_the_url_and_leaves_the_rest_as_sent(): void
    {
        $request = new Request();
        $request->uri = '/a?q=a+b&user%5BPass%5D=x&password&list[]=1';
        $request->url = 'http://localhost/pass?new_password=y=z';

        (new PasswordHidingStorage($this->spy()))->store($request);

        $this->assertSame('/a?q=a+b&user%5BPass%5D=*removed*&password&list[]=1', $request->uri);
        $this->assertSame('http://localhost/pass?new_password=*removed*', $request->url);
    }

    #[Test]
    public function the_other_methods_are_those_of_the_storage(): void
    {
        $spy = $this->spy();
        $storage = new PasswordHidingStorage($spy);
        $search = new Search();

        $this->assertSame('all', $storage->all($search));
        $this->assertSame('find', $storage->find('1'));
        $this->assertSame('latest', $storage->latest($search));
        $this->assertSame('previous', $storage->previous('2', 3, $search));
        $this->assertSame('next', $storage->next('4', 5, $search));
        $this->assertSame('cleanup', $storage->cleanup(true));
        $this->assertSame(
            [
                ['all', [$search]],
                ['find', ['1']],
                ['latest', [$search]],
                ['previous', ['2', 3, $search]],
                ['next', ['4', 5, $search]],
                ['cleanup', [true]],
            ],
            $spy->calls,
        );
    }
}
