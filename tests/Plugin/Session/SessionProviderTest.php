<?php

namespace Touch\Tests\Plugin\Session;

use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use Mezzio\Flash\FlashMessagesInterface;
use Mezzio\Session\SessionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Plugin\Session\SessionProvider;

class SessionProviderTest extends TestCase
{
    protected function setUp(): void
    {
        // whatever another test left
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }
    }

    private function app(SessionProvider $provider): Application
    {
        $kernel = new Kernel(__DIR__ . '/../Fixtures/production.yml');
        $kernel->addProvider($provider);
        return Application::create($kernel);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function unknownOptions(): array
    {
        return [
            'option' => [['cookie_same_site' => 'Lax'], 'cookie_same_site'],
            'persistence' => [['persistence' => ['redis' => []]], 'persistence.redis'],
            'ext' => [['persistence' => ['ext' => ['non_lock' => true]]], 'persistence.ext.non_lock'],
        ];
    }

    #[Test]
    #[DataProvider('unknownOptions')]
    public function an_unknown_option_is_rejected(array $options, string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown SessionProvider option: {$name}");

        $this->app(new SessionProvider($options));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function validOptions(): array
    {
        return [
            'none' => [[]],
            'all' => [[
                'name' => 'app_session-1',
                'cookie_lifetime' => 0,
                'cookie_path' => '/app',
                'cookie_domain' => 'example.com',
                'cookie_secure' => false,
                'cookie_httponly' => false,
                'cookie_samesite' => 'strict',
                'cache_limiter' => '',
                'cache_expire' => 0,
                'persistence' => ['ext' => ['non_locking' => false, 'delete_cookie_on_empty_session' => true]],
            ]],
            'SameSite=None with Secure' => [['cookie_samesite' => 'NONE', 'cookie_secure' => true]],
            'no SameSite' => [['cookie_samesite' => '']],
            'public cache' => [['cache_limiter' => 'public', 'cache_expire' => 5]],
            'empty persistence' => [['persistence' => []]],
        ];
    }

    #[Test]
    #[DataProvider('validOptions')]
    public function valid_options_are_accepted(array $options): void
    {
        $this->expectNotToPerformAssertions();

        $this->app(new SessionProvider($options));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidOptions(): array
    {
        $cases = [
            'name' => ['', '123', '1e3', 'a b', 'a=b', 'a,b', 'a;b', 'a.b', 'a[0', "a\x01b", 5, null],
            'cookie_secure' => ['yes', 1, null],
            'cookie_httponly' => ['1', null],
            'cookie_samesite' => ['Laxx', true, null],
            'cookie_lifetime' => [-1, '60', null],
            'cache_expire' => [-1, '180'],
            'cookie_path' => [null, "/\r\n", '/; Secure'],
            'cookie_domain' => [false],
            'cache_limiter' => ['no-cache', null],
            'persistence' => ['x', null],
        ];
        $data = [];
        foreach ($cases as $key => $values) {
            foreach ($values as $i => $value) {
                $data["{$key} #{$i}"] = [[$key => $value], $key];
            }
        }
        $data['ext'] = [['persistence' => ['ext' => true]], 'persistence.ext'];
        $data['non_locking'] = [['persistence' => ['ext' => ['non_locking' => 'no']]], 'persistence.ext.non_locking'];
        $data['delete cookie'] = [
            ['persistence' => ['ext' => ['delete_cookie_on_empty_session' => 1]]],
            'persistence.ext.delete_cookie_on_empty_session',
        ];
        $data['None with auto'] = [['cookie_samesite' => 'None'], 'cookie_secure'];
        $data['None without Secure'] = [['cookie_samesite' => 'none', 'cookie_secure' => false], 'cookie_secure'];
        return $data;
    }

    #[Test]
    #[DataProvider('invalidOptions')]
    public function an_invalid_value_is_rejected(array $options, string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid SessionProvider option {$key}: it must be ");

        $this->app(new SessionProvider($options));
    }

    #[Test]
    public function a_route_that_does_not_use_the_session_does_not_open_it(): void
    {
        $app = $this->app(new SessionProvider());
        $app->route()->get('/api', fn(ServerRequestInterface $request) => [
            'session' => $request->getAttribute(SessionInterface::class) instanceof SessionInterface,
            'flash' => $request->getAttribute(FlashMessagesInterface::class) instanceof FlashMessagesInterface,
        ]);

        $response = $app->handle(new ServerRequest('GET', '/api'));

        $this->assertSame('{"session":true,"flash":true}', (string) $response->getBody());
        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertSame(PHP_SESSION_NONE, session_status());
    }
}
