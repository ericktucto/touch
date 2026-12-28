<?php

namespace Touch\Tests\Plugin\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Touch\Tests\Integration\BuiltInServer;
use Touch\Tests\Integration\BuiltInServerResponse;
use Touch\Tests\Plugin\Fixtures\Session\SessionDirectory;

/** What Clockwork records of the sessions, end to end and in both orders of the two providers. */
class ClockworkSessionTest extends TestCase
{
    use SessionDirectory;

    /** Options of SessionProvider: CacheClockworkSessionTest runs these tests with the sessions in a cache. */
    protected const array OPTIONS = [];

    protected const string NON_LOCKING = 'no';

    private const string FIXTURE = __DIR__ . '/../Fixtures/SessionServer';

    private ?BuiltInServer $server = null;
    private string $sessions;

    protected function setUp(): void
    {
        $this->sessions = sys_get_temp_dir() . '/touch-clockwork-sessions-' . bin2hex(random_bytes(6));
        mkdir($this->sessions, 0o700);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;
        self::removeDirectory($this->sessions);
    }

    /** @return array<string, array{string}> */
    public static function orders(): array
    {
        return [
            'Clockwork registered before the sessions' => ['before'],
            'Clockwork registered after the sessions' => ['after'],
        ];
    }

    private function server(string $order, ?string $savePath = null): BuiltInServer
    {
        putenv("TOUCH_SESSION_CLOCKWORK={$order}");
        putenv("TOUCH_SESSION_CLOCKWORK_DIR={$this->sessions}/clockwork");
        putenv('TOUCH_SESSION_DIR=' . ($savePath ?? $this->sessions));
        putenv('TOUCH_SESSION_OPTIONS=' . json_encode((object) static::OPTIONS));
        try {
            return $this->server = BuiltInServer::start(self::FIXTURE, ['output_buffering=0']);
        } finally {
            putenv('TOUCH_SESSION_CLOCKWORK');
            putenv('TOUCH_SESSION_CLOCKWORK_DIR');
            putenv('TOUCH_SESSION_DIR');
            putenv('TOUCH_SESSION_OPTIONS');
        }
    }

    private function request(
        string $method,
        string $path,
        string $cookie = '',
        string $form = '',
    ): BuiltInServerResponse {
        $this->assertNotNull($this->server);
        $headers = $cookie === '' ? [] : ["Cookie: {$cookie}"];
        if ($form !== '') {
            $headers = [...$headers, 'Accept: text/html', 'Content-Type: application/x-www-form-urlencoded'];
        }
        return $this->server->request($method, $path, $headers, $form);
    }

    /** The session cookie of the response, without Clockwork's own. */
    private function cookie(BuiltInServerResponse $response): string
    {
        $cookies = preg_grep('/^PHPSESSID=/', $response->headerValues('Set-Cookie')) ?: [];
        $this->assertCount(1, $cookies, $response->body);
        return explode(';', reset($cookies))[0];
    }

    /**
     * What Clockwork answers about the request of a response.
     *
     * @return array<string, mixed>
     */
    private function recorded(BuiltInServerResponse|string $response): array
    {
        $id = is_string($response) ? $response : $response->header('X-Clockwork-Id');
        $this->assertNotSame('', $id);
        $data = $this->request('GET', "/__clockwork/{$id}")->json();
        $this->assertArrayHasKey('userData', $data);
        return $data;
    }

    /**
     * The rows of each table of the Session tab, by title.
     *
     * @param array<string, mixed> $recorded
     * @return array<string, list<array<string, mixed>>>
     */
    private function tables(array $recorded): array
    {
        $tab = $recorded['userData']['session'];
        $this->assertSame('Session', $tab['__meta']['title']);
        unset($tab['__meta']);

        $tables = [];
        foreach ($tab as $table) {
            $this->assertSame('table', $table['__meta']['showAs']);
            $title = $table['__meta']['title'];
            unset($table['__meta']);
            $tables[$title] = array_values($table);
        }
        return $tables;
    }

    /**
     * @param array<string, list<array<string, mixed>>> $tables
     * @return array<string, string>
     */
    private function state(array $tables): array
    {
        return array_column($tables['State'], 'Value', 'Name');
    }

    #[Test]
    #[DataProvider('orders')]
    public function a_login_shows_the_session_as_it_was_saved(string $order): void
    {
        $this->server($order);
        $before = $this->cookie($this->request('GET', '/visits'));

        $response = $this->request('POST', '/sign-in', $before);
        $recorded = $this->recorded($response);
        $tables = $this->tables($recorded);

        $this->assertSame(['visits' => 1, 'user_id' => 7], $recorded['sessionData']);
        $this->assertSame(['State', 'Changes', 'Flash for the next request'], array_keys($tables));
        $cookie = $this->cookie($response);
        $this->assertNotSame($before, $cookie);
        $this->assertSame(
            [
                'Opened' => 'yes',
                'ID' => substr($cookie, strlen('PHPSESSID=')),
                'Regenerated' => 'yes',
                'Saved' => 'yes',
                'Non-locking' => static::NON_LOCKING,
            ],
            $this->state($tables),
        );
        $this->assertSame([['Change' => '+', 'Key' => 'user_id', 'Before' => '', 'After' => 7]], $tables['Changes']);
        $this->assertSame([['Key' => 'notice', 'Value' => 'Welcome']], $tables['Flash for the next request']);
    }

    #[Test]
    #[DataProvider('orders')]
    public function the_next_request_shows_the_flash_messages_it_got(string $order): void
    {
        $this->server($order);
        $cookie = $this->cookie($this->request('POST', '/sign-in'));

        $recorded = $this->recorded($this->request('GET', '/me', $cookie));
        $tables = $this->tables($recorded);

        $this->assertSame(['user_id' => 7], $recorded['sessionData']);
        $this->assertSame(['State', 'Flash for this request'], array_keys($tables));
        $this->assertSame([['Key' => 'notice', 'Value' => 'Welcome']], $tables['Flash for this request']);
        // The session changed: the flash messages aged.
        $this->assertSame('yes', $this->state($tables)['Saved']);
        $this->assertSame('no', $this->state($tables)['Regenerated']);

        $tables = $this->tables($this->recorded($this->request('GET', '/me', $cookie)));

        $this->assertSame(['State'], array_keys($tables));
        $this->assertSame('nothing to save', $this->state($tables)['Saved']);
    }

    #[Test]
    #[DataProvider('orders')]
    public function a_changed_key_shows_both_values(string $order): void
    {
        $this->server($order);
        $cookie = $this->cookie($this->request('GET', '/visits'));

        $tables = $this->tables($this->recorded($this->request('GET', '/visits', $cookie)));

        $this->assertSame([['Change' => '~', 'Key' => 'visits', 'Before' => 1, 'After' => 2]], $tables['Changes']);
    }

    #[Test]
    #[DataProvider('orders')]
    public function a_route_without_session_is_shown_as_not_opened(string $order): void
    {
        $this->server($order);
        $cookie = $this->cookie($this->request('POST', '/sign-in'));

        $recorded = $this->recorded($this->request('GET', '/plain', $cookie));

        $this->assertSame([], $recorded['sessionData']);
        $this->assertSame(['State' => [['Name' => 'Opened', 'Value' => 'no']]], $this->tables($recorded));
    }

    #[Test]
    #[DataProvider('orders')]
    public function a_logout_shows_the_removed_keys(string $order): void
    {
        $this->server($order);
        $cookie = $this->cookie($this->request('POST', '/sign-in'));

        $recorded = $this->recorded($this->request('POST', '/logout', $cookie));

        $this->assertSame([], $recorded['sessionData']);
        $this->assertSame(
            [['Change' => '-', 'Key' => 'user_id', 'Before' => 7, 'After' => '']],
            $this->tables($recorded)['Changes'],
        );
    }

    #[Test]
    #[DataProvider('orders')]
    public function passwords_are_hidden_at_any_level(string $order): void
    {
        $this->server($order);

        $recorded = $this->recorded($this->request('POST', '/secrets'));
        $tables = $this->tables($recorded);

        $user = ['__type__' => 'array', 'name' => 'ana', 'Password' => '*removed*'];
        $this->assertSame(['user' => $user, 'passphrase' => '*removed*'], $recorded['sessionData']);
        $this->assertSame([$user, '*removed*'], array_column($tables['Changes'], 'After'));
        $this->assertSame(
            [['Key' => 'new_password', 'Value' => '*removed*']],
            $tables['Flash for the next request'],
        );
        $shown = json_encode([$recorded['sessionData'], $recorded['userData']], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('hunter2', $shown);
        $this->assertStringNotContainsString('correct-horse', $shown);
        $this->assertStringNotContainsString('swordfish', $shown);
    }

    #[Test]
    #[DataProvider('orders')]
    public function a_form_that_is_not_valid_is_shown_for_the_next_request_and_then_as_the_previous_one(
        string $order,
    ): void {
        $this->server($order);

        $response = $this->request(
            'POST',
            '/register',
            form: 'name=Ana&email=nope&password=hunter2&address[city]=Lima&passphrase=correct-horse',
        );
        $this->assertSame(303, $response->status);
        $recorded = $this->recorded($response);
        $rows = $this->tables($recorded)['Form for the next request'];

        $this->assertSame(['email', 'name', 'address.city', 'passphrase'], array_column($rows, 'Field'));
        $this->assertSame(['nope', 'Ana', 'Lima', '*removed*'], array_column($rows, 'Value'));
        $this->assertNotSame('', $rows[0]['Errors']);
        $this->assertSame('', $rows[1]['Errors']);
        $this->assertStringNotContainsString('correct-horse', json_encode($recorded['userData'], JSON_THROW_ON_ERROR));

        $tables = $this->tables($this->recorded($this->request('GET', '/register', $this->cookie($response))));

        $this->assertSame($rows, $tables['Previous form']);
        $this->assertArrayNotHasKey('Form for the next request', $tables);
    }

    #[Test]
    #[DataProvider('orders')]
    public function a_session_that_could_not_be_saved_is_shown_as_such(string $order): void
    {
        $this->server($order, "{$this->sessions}/missing");

        $response = $this->request('GET', '/visits');
        $this->assertSame(500, $response->status);
        // The API of Clockwork does not use the session, so the same server can answer.
        $state = $this->state($this->tables($this->recorded($response)));

        $this->assertSame('yes', $state['Opened']);
        $this->assertSame('no: opening or saving failed', $state['Saved']);
        $this->assertSame('The data shown is what was left in memory, not what is saved', $state['Note']);
    }

    #[Test]
    #[DataProvider('orders')]
    public function a_session_that_could_not_be_opened_is_not_shown_as_unused(string $order): void
    {
        $this->server($order, "{$this->sessions}/missing");

        $response = $this->request('GET', '/me', 'PHPSESSID=' . str_repeat('a', 32));
        $this->assertSame(500, $response->status);
        $recorded = $this->recorded($response);

        $this->assertSame([], $recorded['sessionData']);
        $this->assertSame(['State'], array_keys($this->tables($recorded)));
        $this->assertSame(['Opened' => 'no: opening failed'], $this->state($this->tables($recorded)));
    }

    /** The next request of the same process brings its own report, which replaces what was shown of the first. */
    #[Test]
    #[DataProvider('orders')]
    public function the_next_request_of_a_process_does_not_show_the_previous_session(string $order): void
    {
        $this->server($order);

        $recorded = $this->recorded($this->request('GET', '/login-then-plain')->body);

        $this->assertSame('/plain', $recorded['uri']);
        $this->assertSame([], $recorded['sessionData']);
        $this->assertSame(['State' => [['Name' => 'Opened', 'Value' => 'no']]], $this->tables($recorded));
    }
}
