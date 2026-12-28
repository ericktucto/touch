<?php

namespace Touch\Tests\Integration;

use DI\CompiledContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Exceptions\InvalidConfigException;
use Touch\Http\Request;

/**
 * The `trusted_proxies` config key, with the request that the application builds from PHP's globals.
 */
class TrustedProxiesTest extends TestCase
{
    private const string VARIABLE = 'TOUCH_T_PROXIES';

    /** @var array<array-key, mixed> */
    private array $server;
    /** @var array<array-key, mixed> */
    private array $env;
    private string $project;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->env = $_ENV;
        $this->project = sys_get_temp_dir() . '/touch-proxies-' . bin2hex(random_bytes(6));
        mkdir($this->project);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_ENV = $this->env;
        foreach (['cache', ''] as $directory) {
            foreach (array_filter(glob("{$this->project}/{$directory}/*") ?: [], 'is_file') as $file) {
                unlink($file);
            }
        }
        if (is_dir("{$this->project}/cache")) {
            rmdir("{$this->project}/cache");
        }
        rmdir($this->project);
    }

    /**
     * The request the application gets for a call with these headers.
     *
     * @param string $config YAML of `trusted_proxies`; `''` leaves the key out
     * @param array<string, string> $server
     */
    private function request(string $config, array $server = [], bool $compiled = false): Request
    {
        $key = $config === '' ? '' : "trusted_proxies: {$config}\n";
        file_put_contents("{$this->project}/config.yml", "env: testing\n{$key}");
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/users?page=2',
            'HTTP_HOST' => 'internal.local',
            'SERVER_PORT' => '8080',
            'REMOTE_ADDR' => '10.0.0.1',
            ...$server,
        ];
        $kernel = new Kernel($this->project);
        if ($compiled) {
            $kernel->getBuilder()->enableCompilation(
                "{$this->project}/cache",
                'CompiledContainer' . bin2hex(random_bytes(6)),
            );
        }
        $app = Application::create($kernel);
        if ($compiled) {
            $this->assertInstanceOf(CompiledContainer::class, $app->getContainer());
        }
        $request = $app->getContainer()->get(ServerRequestInterface::class);
        $this->assertInstanceOf(Request::class, $request);

        return $request;
    }

    /**
     * @param array<string, string> $headers By the name of the header after `X-Forwarded-`, such as `PROTO`.
     * @return array<string, string>
     */
    private function forwarded(array $headers): array
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server["HTTP_X_FORWARDED_{$name}"] = $value;
        }

        return $server;
    }

    private const array ALL = [
        'FOR' => '203.0.113.7',
        'PROTO' => 'https',
        'HOST' => 'api.example.com',
        'PORT' => '443',
    ];

    #[Test]
    public function without_the_key_the_headers_are_ignored(): void
    {
        $request = $this->request('', $this->forwarded(self::ALL));

        $this->assertSame('http://internal.local:8080/users?page=2', (string) $request->getUri());
        $this->assertSame('10.0.0.1', $request->clientIp());
    }

    /** @return array<string, array{string, string}> */
    public static function trusting(): array
    {
        return [
            'an IP' => ['["10.0.0.1"]', '10.0.0.1'],
            'an IPv4 range' => ['["192.0.2.1", "10.0.0.0/8"]', '10.200.3.4'],
            'a range that does not end in a byte' => ['["10.0.0.0/12"]', '10.15.255.255'],
            'an IPv6' => ['["2001:db8::1"]', '2001:0db8:0000::0001'],
            'an IPv6 range' => ['["2001:db8::/32"]', '2001:db8:ffff::5'],
            'every IPv4' => ['["0.0.0.0/0"]', '198.51.100.1'],
            'any' => ["'*'", '198.51.100.1'],
            'an IPv4 inside an IPv6' => ['["127.0.0.1"]', '::ffff:127.0.0.1'],
            'an IPv4 range and an IPv4 inside an IPv6' => ['["10.0.0.0/8"]', '::ffff:a00:1'],
            'a range written as IPv4 inside IPv6' => ['["::ffff:10.0.0.0/104"]', '10.0.0.1'],
            'any, with an IPv4 inside an IPv6' => ["'*'", '::ffff:10.0.0.1'],
            'a comma separated text' => ["'192.0.2.1 , 10.0.0.1, '", '10.0.0.1'],
        ];
    }

    #[Test]
    #[DataProvider('trusting')]
    public function a_trusted_proxy_gives_the_url_and_the_client(string $config, string $remoteAddr): void
    {
        $request = $this->request($config, ['REMOTE_ADDR' => $remoteAddr, ...$this->forwarded(self::ALL)]);

        $this->assertSame('https://api.example.com/users?page=2', (string) $request->getUri());
        $this->assertSame('api.example.com', $request->getHeaderLine('Host'));
        $this->assertSame('203.0.113.7', $request->clientIp());
        $this->assertSame($remoteAddr, $request->getServerParams()['REMOTE_ADDR']);
    }

    /** @return array<string, array{string, string}> */
    public static function mapped(): array
    {
        return [
            'the client' => ['::ffff:203.0.113.7', '203.0.113.7'],
            'the client, with a port' => ['[::ffff:203.0.113.7]:5678', '203.0.113.7'],
            'a proxy in the chain' => ['203.0.113.7, ::ffff:10.0.0.2', '203.0.113.7'],
            'no header: who connects' => ['', '10.0.0.1'],
        ];
    }

    #[Test]
    #[DataProvider('mapped')]
    public function an_ipv4_inside_an_ipv6_is_an_ipv4(string $header, string $client): void
    {
        $request = $this->request(
            '["10.0.0.0/8"]',
            ['REMOTE_ADDR' => '::ffff:10.0.0.1', ...$this->forwarded(['FOR' => $header])],
        );

        $this->assertSame($client, $request->clientIp());
    }

    /** @return array<string, array{string, string}> */
    public static function notTrusting(): array
    {
        return [
            'another IP' => ['["10.0.0.2"]', '10.0.0.1'],
            'out of the range' => ['["10.0.0.0/12"]', '10.16.0.0'],
            'out of the IPv6 range' => ['["2001:db8::/32"]', '2001:db9::1'],
            'an IPv4 against IPv6' => ['["::/0"]', '10.0.0.1'],
            'no address' => ['["0.0.0.0/0"]', ''],
            'any, without an address' => ["'*'", ''],
            'any, with a socket' => ["'*'", 'unix:'],
            'an empty list' => ['[]', '10.0.0.1'],
            'an empty text' => ["''", '10.0.0.1'],
        ];
    }

    #[Test]
    #[DataProvider('notTrusting')]
    public function the_headers_of_who_is_not_trusted_are_ignored(string $config, string $remoteAddr): void
    {
        $request = $this->request($config, ['REMOTE_ADDR' => $remoteAddr, ...$this->forwarded(self::ALL)]);

        $this->assertSame('http://internal.local:8080/users?page=2', (string) $request->getUri());
        $this->assertSame($remoteAddr, $request->clientIp());
    }

    #[Test]
    public function the_proxies_can_come_from_an_environment_variable(): void
    {
        $_ENV[self::VARIABLE] = '192.0.2.1, 10.0.0.0/8';

        $request = $this->request('${' . self::VARIABLE . '}', $this->forwarded(self::ALL));

        $this->assertSame('203.0.113.7', $request->clientIp());
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function urls(): array
    {
        return [
            'only the scheme, with the port of the host' => [['PROTO' => 'https'], 'https://internal.local'],
            'the scheme in any case' => [['PROTO' => 'HTTPS'], 'https://internal.local'],
            'the first of several' => [['PROTO' => 'https, http'], 'https://internal.local'],
            'the first host' => [['HOST' => 'a.example.com, b.example.com'], 'http://a.example.com'],
            'the port of the host' => [['HOST' => 'a.example.com:8443'], 'http://a.example.com:8443'],
            'the port header wins' => [
                ['HOST' => 'a.example.com:8443', 'PORT' => '9000'],
                'http://a.example.com:9000',
            ],
            'only the port' => [['PORT' => '9000'], 'http://internal.local:9000'],
            'the first port' => [['PORT' => '9000, 9001'], 'http://internal.local:9000'],
            'an IPv6 host' => [['HOST' => '[2001:db8::1]:8443'], 'http://[2001:db8::1]:8443'],
            'a valid scheme with a wrong host' => [
                ['PROTO' => 'https', 'HOST' => 'evil.example/path'],
                'https://internal.local',
            ],
        ];
    }

    /** @param array<string, string> $headers */
    #[Test]
    #[DataProvider('urls')]
    public function the_url_follows_the_headers(array $headers, string $base): void
    {
        $request = $this->request("'*'", $this->forwarded($headers));

        $this->assertSame("{$base}/users?page=2", (string) $request->getUri());
    }

    #[Test]
    public function the_port_of_the_host_header_is_the_one_of_the_client(): void
    {
        $request = $this->request("'*'", ['HTTP_HOST' => 'localhost:8000', ...$this->forwarded(['PROTO' => 'https'])]);

        $this->assertSame('https://localhost:8000/users?page=2', (string) $request->getUri());
    }

    /** @return array<string, array{string, string}> */
    public static function wrongValues(): array
    {
        return [
            'another scheme' => ['PROTO', 'ftp'],
            'a scheme like Symfony reads' => ['PROTO', 'on'],
            'a host with a path' => ['HOST', 'example.com/evil'],
            'a host with a user' => ['HOST', 'user@example.com'],
            'a host with a space' => ['HOST', 'exa mple.com'],
            'a host with a wrong port' => ['HOST', 'example.com:99999'],
            'a wrong IPv6 host' => ['HOST', '[:::::]'],
            'an empty first host' => ['HOST', ', example.com'],
            'a port that is not a number' => ['PORT', '80a'],
            'a port of zero' => ['PORT', '0'],
            'a port too big' => ['PORT', '65536'],
            'an IP that is not one' => ['FOR', 'unknown'],
        ];
    }

    #[Test]
    #[DataProvider('wrongValues')]
    public function a_value_that_is_not_valid_is_not_used(string $header, string $value): void
    {
        $request = $this->request("'*'", $this->forwarded([$header => $value]));

        $this->assertSame('http://internal.local:8080/users?page=2', (string) $request->getUri());
        $this->assertSame('10.0.0.1', $request->clientIp());
    }

    /** @return array<string, array{string, string}> */
    public static function chains(): array
    {
        return [
            'one' => ['203.0.113.7', '203.0.113.7'],
            'what the client wrote is left out' => ['1.1.1.1, 203.0.113.7, 10.0.0.2', '203.0.113.7'],
            'all trusted' => ['10.0.0.3, 10.0.0.2', '10.0.0.3'],
            'a port' => ['203.0.113.7:5678', '203.0.113.7'],
            'an IPv6' => ['2001:db8::7', '2001:db8::7'],
            'an IPv6 with a port' => ['[2001:db8::7]:5678, 10.0.0.2', '2001:db8::7'],
            'an IPv6 in brackets' => ['[2001:db8::7]', '2001:db8::7'],
            'empty entries' => ['203.0.113.7, , 10.0.0.2,', '203.0.113.7'],
            'a wrong entry ends the search' => ['1.1.1.1, unknown, 10.0.0.2', '10.0.0.2'],
            'the last proxy before a wrong entry' => ['6.6.6.6, garbage, 10.0.0.2', '10.0.0.2'],
            'a wrong entry first' => ['1.1.1.1, unknown', '10.0.0.1'],
            'nothing' => ['', '10.0.0.1'],
        ];
    }

    #[Test]
    #[DataProvider('chains')]
    public function the_client_is_the_first_from_the_right_that_is_not_a_proxy(string $header, string $client): void
    {
        $request = $this->request('["10.0.0.0/8"]', $this->forwarded(['FOR' => $header]));

        $this->assertSame($client, $request->clientIp());
    }

    #[Test]
    public function with_any_only_who_connects_is_a_proxy(): void
    {
        $request = $this->request("'*'", $this->forwarded(['FOR' => '1.1.1.1, 10.0.0.2']));

        $this->assertSame('10.0.0.2', $request->clientIp());
    }

    #[Test]
    public function the_client_ip_stays_in_the_copies_of_the_request(): void
    {
        $request = $this->request("'*'", $this->forwarded(self::ALL));

        $copy = $request->withAttribute('user', 'ana')->withHeader('X-Other', 'x');

        $this->assertSame('203.0.113.7', $copy->clientIp());
    }

    #[Test]
    public function without_an_address_the_client_ip_is_empty(): void
    {
        $this->assertSame('', (new Request('GET', '/'))->clientIp());
    }

    #[Test]
    public function a_route_sees_the_forwarded_request_with_a_compiled_container(): void
    {
        $request = $this->request('["10.0.0.0/8"]', $this->forwarded(self::ALL), compiled: true);

        $this->assertSame('https://api.example.com/users?page=2', (string) $request->getUri());
        $this->assertSame('203.0.113.7', $request->clientIp());
    }

    /** @return array<string, array{0: string, 1?: string}> */
    public static function wrongConfigs(): array
    {
        return [
            'a name' => ['["proxy.local"]', 'entry 1 is not an IP or a CIDR range'],
            'a number' => ['[10]'],
            'a boolean' => ['true'],
            'nothing' => [''],
            'a map' => ['{a: 10.0.0.1}'],
            'any in a list' => ["['*']", "entry 1 is '*', which only works on its own"],
            'any in a text' => ["'*, 10.0.0.1'"],
            'an IPv4 prefix too long' => ['["10.0.0.1/33"]', 'entry 1 is not a valid CIDR range'],
            'an IPv6 prefix too long' => ['["::/129"]'],
            'an empty prefix' => ['["10.0.0.0/"]'],
            'a mask' => ['["10.0.0.0/255.0.0.0"]'],
        ];
    }

    #[Test]
    #[DataProvider('wrongConfigs')]
    public function a_wrong_value_fails_when_the_application_is_created(string $config, string $message = ''): void
    {
        file_put_contents("{$this->project}/config.yml", "env: testing\ntrusted_proxies: {$config}\n");

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage("Config 'trusted_proxies' is not valid: {$message}");

        Application::create(new Kernel($this->project));
    }
}
