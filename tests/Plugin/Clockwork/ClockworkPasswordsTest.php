<?php

namespace Touch\Tests\Plugin\Clockwork;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Touch\Tests\Integration\BuiltInServer;

/** The passwords in what Clockwork saves of real requests: only there are php://input and the globals the request's. */
class ClockworkPasswordsTest extends TestCase
{
    private const string FIXTURE = __DIR__ . '/../Fixtures/ClockworkServer';

    private ?BuiltInServer $server = null;
    private string $storage;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/touch-clockwork-passwords-' . bin2hex(random_bytes(6));
        putenv("TOUCH_CLOCKWORK_DIR={$this->storage}");
        try {
            $this->server = BuiltInServer::start(self::FIXTURE);
        } finally {
            putenv('TOUCH_CLOCKWORK_DIR');
        }
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;
        if (is_dir($this->storage)) {
            foreach (array_diff(scandir($this->storage) ?: [], ['.', '..']) as $file) {
                unlink("{$this->storage}/{$file}");
            }
            rmdir($this->storage);
        }
    }

    /**
     * Sends a request and reads what Clockwork saved of it. None of the secrets may be anywhere in its files, except
     * in the headers, which are saved as they are.
     *
     * @param list<string> $secrets
     * @return array<string, mixed>
     */
    private function saved(string $method, string $path, string $type, string $body, array $secrets): array
    {
        $this->assertNotNull($this->server);
        $headers = ["Content-Type: {$type}", 'Cookie: Passkey=in-cookie'];
        $response = $this->server->request($method, $path, $headers, $body);
        $this->assertSame(200, $response->status, $response->body);
        $id = $response->header('X-Clockwork-Id');
        $this->assertNotSame('', $id);

        $json = (string) file_get_contents("{$this->storage}/{$id}.json");
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $files = (string) json_encode(array_diff_key($data, ['headers' => null]), JSON_UNESCAPED_SLASHES);
        foreach (array_diff(scandir($this->storage) ?: [], ['.', '..', "{$id}.json"]) as $file) {
            $files .= (string) file_get_contents("{$this->storage}/{$file}");
        }
        foreach ([...$secrets, 'in-cookie'] as $secret) {
            $this->assertStringNotContainsString($secret, $files);
        }
        $this->assertSame(['Passkey' => '*removed*'], $data['cookies']);

        return $data;
    }

    /** @return array<string, array{string}> */
    public static function methods(): array
    {
        return ['POST' => ['POST'], 'PUT' => ['PUT']];
    }

    #[Test]
    #[DataProvider('methods')]
    public function the_passwords_of_a_form_and_of_the_query_are_not_saved(string $method): void
    {
        $data = $this->saved(
            $method,
            '/login?passcode=in-query&page=2',
            'application/x-www-form-urlencoded',
            'email=a&password=in-body&user[Password]=in-nested',
            ['in-query', 'in-body', 'in-nested'],
        );

        // Clockwork's serializer marks the nested arrays with `__type__`.
        $user = ['__type__' => 'array', 'Password' => '*removed*'];
        $this->assertSame(['email' => 'a', 'password' => '*removed*', 'user' => $user], $data['postData']);
        // PHP leaves nothing to Clockwork in the body of a POST form, but the raw text in the one of a PUT.
        $parsed = ['email' => 'a', 'password' => '*removed*', 'user' => ['Password' => '*removed*']];
        $this->assertSame($method === 'PUT' ? $parsed : null, $data['requestData']);
        $this->assertSame(['passcode' => '*removed*', 'page' => '2'], $data['getData']);
        $this->assertSame('/login?passcode=*removed*&page=2', $data['uri']);
        $this->assertStringEndsWith('/login?passcode=*removed*&page=2', $data['url']);
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function unreadBodies(): array
    {
        $multipart = "--B\r\nContent-Disposition: form-data; name=\"password\"\r\n\r\nin-body\r\n--B--\r\n";

        return [
            // Empty and not absent: PHP's HTTP client would send the urlencoded one.
            'a form without content type' => ['POST', '', 'email=a&password=in-body', '*removed*'],
            'a multipart PUT without boundary' => ['PUT', 'multipart/form-data', $multipart, '*removed*'],
            'a text without passwords' => ['POST', 'text/plain', 'just a note', 'just a note'],
        ];
    }

    #[Test]
    #[DataProvider('unreadBodies')]
    public function a_body_that_cannot_be_read_is_not_saved_if_it_mentions_a_password(
        string $method,
        string $type,
        string $body,
        string $saved,
    ): void {
        $data = $this->saved($method, '/login', $type, $body, ['in-body']);

        $this->assertSame($saved, $data['requestData']);
    }

    #[Test]
    public function the_passwords_of_a_json_body_are_not_saved_at_any_level(): void
    {
        $body = '{"email":"a","user":{"Password":"in-json","logins":[{"passphrase":"in-list"}]}}';

        $data = $this->saved('POST', '/login', 'application/json', $body, ['in-json', 'in-list']);

        $this->assertSame('a', $data['requestData']['email']);
        $this->assertSame('*removed*', $data['requestData']['user']['Password']);
        $this->assertSame('*removed*', $data['requestData']['user']['logins'][0]['passphrase']);
    }
}
