<?php

namespace Touch\Tests\Plugin\Session;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Mezzio\Session\Session;
use Mezzio\Session\SessionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Touch\Plugin\Session\CachePersistence;
use Touch\Tests\Plugin\Fixtures\Session\SpyPool;

class CachePersistenceTest extends TestCase
{
    private const string ID = '0123456789abcdef0123456789abcdef';

    private SpyPool $pool;
    private int $poolsMade = 0;

    protected function setUp(): void
    {
        $this->pool = new SpyPool();
    }

    /** @param array<string, mixed> $options */
    private function persistence(array $options = []): CachePersistence
    {
        return new CachePersistence(
            function (): SpyPool {
                $this->poolsMade++;
                return $this->pool;
            },
            [
                'name' => 'touch',
                'cookie_secure' => false,
                'persistence' => ['cache' => ['pool' => 'sessions', 'lifetime' => 100]],
                ...$options,
            ],
            true,
        );
    }

    private function request(string $cookie = self::ID): ServerRequestInterface
    {
        return new ServerRequest('GET', '/', $cookie === '' ? [] : ['Cookie' => "touch={$cookie}"]);
    }

    /** The key of the pool for a session id. */
    private function key(string $id): string
    {
        return 'touch.session.' . substr(hash('sha256', $id), 0, 32);
    }

    /** @param array<string, mixed> $data */
    private function seed(array $data, string $id = self::ID, int $lifetime = 100): void
    {
        $item = $this->pool->pool->getItem($this->key($id));
        $this->pool->pool->save($item->set($data)->expiresAfter($lifetime));
    }

    /** @return array<string, mixed>|null */
    private function stored(string $id = self::ID): ?array
    {
        $item = $this->pool->pool->getItem($this->key($id));

        return $item->isHit() ? $item->get() : null;
    }

    private function expiry(string $id = self::ID): float
    {
        return $this->pool->pool->getItem($this->key($id))->getMetadata()['expiry'];
    }

    /** @return array{CachePersistence, SessionInterface} a persistence with its session already open */
    private function open(string $cookie = self::ID): array
    {
        $persistence = $this->persistence();

        return [$persistence, $persistence->initializeSessionFromRequest($this->request($cookie))];
    }

    private function save(CachePersistence $persistence, SessionInterface $session): ResponseInterface
    {
        return $persistence->persistSession($session, new Response());
    }

    /** The id in the session cookie of the response. */
    private function cookieId(ResponseInterface $response): string
    {
        $this->assertSame(1, preg_match('/^touch=([^;]*)/', $response->getHeaderLine('Set-Cookie'), $match));

        return $match[1];
    }

    #[Test]
    public function the_session_is_read_from_the_pool(): void
    {
        $this->seed(['user' => 'ana']);

        [$persistence, $session] = $this->open();

        $this->assertSame(['user' => 'ana'], $session->toArray());
        $this->assertTrue($persistence->isUsed());
        $this->assertFalse($persistence->openFailed());
        $this->assertSame(['user' => 'ana'], $persistence->initialData());
        $this->assertNull($persistence->savedId());
    }

    #[Test]
    public function the_cookie_params_are_read_without_a_cookie_header(): void
    {
        $this->seed(['user' => 'ana']);
        $request = (new ServerRequest('GET', '/'))->withCookieParams(['touch' => self::ID]);

        $session = $this->persistence()->initializeSessionFromRequest($request);

        $this->assertSame('ana', $session->get('user'));
    }

    #[Test]
    public function an_unknown_id_is_not_used(): void
    {
        [$persistence, $session] = $this->open(str_repeat('a', 32));
        $session->set('user', 'ana');

        $response = $this->save($persistence, $session);

        $id = $this->cookieId($response);
        $this->assertNotSame(str_repeat('a', 32), $id);
        $this->assertNull($this->stored(str_repeat('a', 32)));
        $this->assertSame(['user' => 'ana'], $this->stored($id));
    }

    /** @return array<string, array{mixed}> */
    public static function uselessCookies(): array
    {
        return [
            'forbidden in a PSR-6 key' => ['{}()/\@:'],
            'too short' => ['abc'],
            'upper case' => [strtoupper(self::ID)],
            'with a new line' => [self::ID . "\n"],
            'empty' => [''],
            'an array' => [['x']],
        ];
    }

    #[Test]
    #[DataProvider('uselessCookies')]
    public function a_cookie_that_is_not_an_id_is_as_no_cookie(mixed $cookie): void
    {
        $persistence = $this->persistence();

        $session = $persistence->initializeSessionFromRequest(
            (new ServerRequest('GET', '/'))->withCookieParams(['touch' => $cookie]),
        );
        $response = $this->save($persistence, $session);

        $this->assertSame([], $session->toArray());
        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertSame([], $this->pool->keys);
        $this->assertSame('', $persistence->savedId());
    }

    #[Test]
    public function the_pool_is_not_made_until_it_is_needed(): void
    {
        [$persistence, $session] = $this->open('');
        $this->save($persistence, $session);
        $this->assertSame(0, $this->poolsMade);

        [$persistence, $session] = $this->open();
        $session->set('user', 'ana');
        $this->save($persistence, $session);
        $this->assertSame(1, $this->poolsMade);
    }

    #[Test]
    public function a_session_that_was_not_used_is_not_saved(): void
    {
        $this->seed(['user' => 'ana']);
        $persistence = $this->persistence();

        $response = $this->save($persistence, new Session([], ''));

        $this->assertSame([], $response->getHeaders());
        $this->assertSame(0, $this->poolsMade);
    }

    #[Test]
    public function a_login_changes_the_id_and_deletes_the_old_entry(): void
    {
        $this->seed(['visits' => 1]);
        [$persistence, $session] = $this->open();
        $session = $session->regenerate();
        $session->set('user', 'ana');

        $response = $this->save($persistence, $session);

        $id = $this->cookieId($response);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
        $this->assertNotSame(self::ID, $id);
        $this->assertNull($this->stored());
        $this->assertSame(['visits' => 1, 'user' => 'ana'], $this->stored($id));
        $this->assertSame($id, $persistence->savedId());
        $this->assertSame(['visits' => 1], $persistence->initialData());
    }

    #[Test]
    public function a_change_without_regenerate_keeps_the_id(): void
    {
        $this->seed(['visits' => 1], lifetime: 10);
        [$persistence, $session] = $this->open();
        $session->set('visits', 2);

        $response = $this->save($persistence, $session);

        $this->assertSame(self::ID, $this->cookieId($response));
        $this->assertSame(['visits' => 2], $this->stored());
        $this->assertGreaterThan(time() + 90, $this->expiry());
        $this->assertSame(self::ID, $persistence->savedId());
        $this->assertTrue($response->hasHeader('Cache-Control'));
    }

    #[Test]
    public function a_request_without_changes_renews_the_life_and_sends_no_cookie(): void
    {
        $this->seed(['user' => 'ana'], lifetime: 10);
        [$persistence, $session] = $this->open();

        $response = $this->save($persistence, $session);

        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertTrue($response->hasHeader('Cache-Control'));
        $this->assertSame(['user' => 'ana'], $this->stored());
        $this->assertGreaterThan(time() + 90, $this->expiry());
        $this->assertSame(self::ID, $persistence->savedId());
    }

    #[Test]
    public function renewing_keeps_what_another_request_saved_meanwhile(): void
    {
        $this->seed(['visits' => 1]);
        [$persistence, $session] = $this->open();
        $this->seed(['visits' => 2]);

        $this->save($persistence, $session);

        $this->assertSame(['visits' => 2], $this->stored());
    }

    /** @return array<string, array{bool}> */
    public static function changedOrNot(): array
    {
        return ['changed' => [true], 'unchanged' => [false]];
    }

    #[Test]
    #[DataProvider('changedOrNot')]
    public function a_session_deleted_meanwhile_is_not_brought_back(bool $changed): void
    {
        $this->seed(['user' => 'ana']);
        [$persistence, $session] = $this->open();
        if ($changed) {
            $session->set('visits', 1);
        }
        // the logout of a request that ran at the same time
        $this->pool->pool->deleteItem($this->key(self::ID));

        $response = $this->save($persistence, $session);

        $this->assertNull($this->stored());
        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertSame('', $persistence->savedId());
    }

    /** As symfony/cache with a Redis that goes down during the request: the read is a miss and the delete fails. */
    #[Test]
    #[DataProvider('changedOrNot')]
    public function a_pool_that_stops_answering_is_an_error(bool $changed): void
    {
        $this->seed(['user' => 'ana']);
        [$persistence, $session] = $this->open();
        if ($changed) {
            $session->set('visits', 1);
        }
        $this->pool->pool->clear();
        $this->pool->deleteFails = true;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The session could not be saved: the cache pool does not answer');

        $this->save($persistence, $session);
    }

    /** A read that fails once, in a pool that answers a miss for it: the session is still there afterwards. */
    #[Test]
    #[DataProvider('changedOrNot')]
    public function a_miss_that_is_not_real_deletes_nothing(bool $changed): void
    {
        $this->seed(['user' => 'ana']);
        [$persistence, $session] = $this->open();
        if ($changed) {
            $session->set('visits', 1);
        }
        $this->pool->getMisses = true;

        $response = $this->save($persistence, $session);

        $this->assertSame(['user' => 'ana'], $this->stored());
        $this->assertFalse($response->hasHeader('Set-Cookie'));
    }

    #[Test]
    public function the_id_is_not_in_the_key_of_the_pool(): void
    {
        $this->seed(['user' => 'ana']);
        [$persistence, $session] = $this->open();
        $response = $this->save($persistence, $session->regenerate());

        $this->assertNotSame([], $this->pool->keys);
        foreach ($this->pool->keys as $key) {
            $this->assertStringNotContainsString(self::ID, $key);
            $this->assertStringNotContainsString($this->cookieId($response), $key);
            $this->assertLessThanOrEqual(64, strlen($key));
        }
    }

    /** @return array<string, array{string, string}> */
    public static function brokenFactories(): array
    {
        return ['reading' => [self::ID, 'opened'], 'writing' => ['', 'saved']];
    }

    #[Test]
    #[DataProvider('brokenFactories')]
    public function a_pool_that_cannot_be_made_is_an_error_of_the_session(string $cookie, string $action): void
    {
        $persistence = new CachePersistence(fn(): never => throw new RuntimeException('No Redis'), []);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("The session could not be {$action}: No Redis");

        $session = $persistence->initializeSessionFromRequest(
            (new ServerRequest('GET', '/'))->withCookieParams([ini_get('session.name') => $cookie]),
        );
        $session->set('user', 'ana');
        $this->save($persistence, $session);
    }

    #[Test]
    public function an_emptied_session_is_deleted_and_its_cookie_expired(): void
    {
        $this->seed(['user' => 'ana']);
        [$persistence, $session] = $this->open();
        $session->clear();

        $response = $this->save($persistence, $session->regenerate());

        $this->assertNull($this->stored());
        $this->assertSame('', $this->cookieId($response));
        $this->assertStringContainsString('Max-Age=-', $response->getHeaderLine('Set-Cookie'));
        $this->assertSame('', $persistence->savedId());
    }

    #[Test]
    public function an_empty_session_of_a_request_without_cookie_sends_none(): void
    {
        [$persistence, $session] = $this->open('');

        $response = $this->save($persistence, $session->regenerate());

        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertSame([], $this->pool->keys);
    }

    #[Test]
    public function persist_session_for_sets_the_life_of_the_cookie_only(): void
    {
        [$persistence, $session] = $this->open('');
        $this->assertInstanceOf(Session::class, $session);
        $session->persistSessionFor(3600);

        $response = $this->save($persistence, $session);

        $this->assertStringContainsString('Max-Age=3600', $response->getHeaderLine('Set-Cookie'));
        $this->assertLessThanOrEqual(time() + 101, $this->expiry($this->cookieId($response)));
    }

    #[Test]
    public function what_is_not_given_comes_from_php_ini(): void
    {
        $persistence = new CachePersistence(fn(): SpyPool => $this->pool, []);
        $session = $persistence->initializeSessionFromRequest(new ServerRequest('GET', '/'));
        $session->set('user', 'ana');

        $response = $this->save($persistence, $session);

        $this->assertStringStartsWith(ini_get('session.name') . '=', $response->getHeaderLine('Set-Cookie'));
        preg_match('/=([0-9a-f]{32})/', $response->getHeaderLine('Set-Cookie'), $match);
        $this->assertEqualsWithDelta(time() + (int) ini_get('session.gc_maxlifetime'), $this->expiry($match[1]), 5);
    }

    #[Test]
    public function initialize_id_gives_the_id_that_is_saved(): void
    {
        $this->seed(['user' => 'ana']);
        [$persistence, $session] = $this->open();
        $this->assertSame($session, $persistence->initializeId($session));

        $regenerated = $persistence->initializeId($session->regenerate());
        $this->assertInstanceOf(Session::class, $regenerated);
        $id = $regenerated->getId();
        $this->assertNotSame(self::ID, $id);
        $this->assertTrue($regenerated->isRegenerated());
        $this->assertSame($regenerated, $persistence->initializeId($regenerated));

        $response = $this->save($persistence, $regenerated);

        $this->assertSame($id, $this->cookieId($response));
        $this->assertSame($id, $persistence->savedId());
        $this->assertSame(['user' => 'ana'], $this->stored($id));
        $this->assertNull($this->stored());
    }

    #[Test]
    public function initialize_id_of_a_new_session_keeps_its_data(): void
    {
        [$persistence, $session] = $this->open('');
        $session->set('user', 'ana');
        $initialized = $persistence->initializeId($session);
        $this->assertInstanceOf(Session::class, $initialized);

        $response = $this->save($persistence, $initialized);

        $this->assertSame($initialized->getId(), $this->cookieId($response));
        $this->assertSame(['user' => 'ana'], $this->stored($initialized->getId()));
    }

    #[Test]
    public function a_pool_that_cannot_be_read_is_an_error(): void
    {
        $this->pool->getThrows = true;
        $persistence = $this->persistence();

        try {
            $persistence->initializeSessionFromRequest($this->request());
            $this->fail('The session has to fail to open');
        } catch (RuntimeException $exception) {
            $this->assertSame('The session could not be opened: Connection refused', $exception->getMessage());
        }

        $this->assertTrue($persistence->openFailed());
        $this->assertFalse($persistence->isUsed());
        $this->assertFalse($this->save($persistence, new Session([], ''))->hasHeader('Set-Cookie'));
    }

    #[Test]
    #[DataProvider('changedOrNot')]
    public function a_session_the_pool_does_not_save_is_an_error(bool $changed): void
    {
        $this->seed(['user' => 'ana']);
        [$persistence, $session] = $this->open();
        if ($changed) {
            $session->set('visits', 1);
        }
        $this->pool->saveFails = true;

        try {
            $this->save($persistence, $session);
            $this->fail('The session has to fail to save');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'The session could not be saved: the cache pool did not save it',
                $exception->getMessage(),
            );
        }
        $this->assertNull($persistence->savedId());
    }

    /** @return array<string, array{string}> */
    public static function waysToDelete(): array
    {
        return ['a login' => ['login'], 'emptying it' => ['clear']];
    }

    #[Test]
    #[DataProvider('waysToDelete')]
    public function an_entry_that_cannot_be_deleted_is_an_error_and_nothing_new_is_saved(string $way): void
    {
        $this->seed(['user' => 'ana']);
        [$persistence, $session] = $this->open();
        if ($way === 'login') {
            $session = $session->regenerate();
        } else {
            $session->clear();
        }
        $this->pool->deleteFails = true;
        $this->pool->keys = [];

        try {
            $this->save($persistence, $session);
            $this->fail('The session has to fail to save');
        } catch (RuntimeException $exception) {
            $this->assertStringStartsWith('The session could not be saved: ', $exception->getMessage());
        }
        // only the delete asked for a key: no new entry
        $this->assertSame([$this->key(self::ID)], $this->pool->keys);
        $this->assertNull($persistence->savedId());
    }
}
