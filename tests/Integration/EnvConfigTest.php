<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Exceptions\InvalidConfigException;

class EnvConfigTest extends TestCase
{
    private const array VARIABLES = [
        'TOUCH_T_HOST',
        'TOUCH_T_PASSWORD',
        'TOUCH_T_EMPTY',
        'TOUCH_T_MISSING',
        'TOUCH_T_ENV',
        'TOUCH_T_DEBUG',
        'HTTP_TOUCH_T_HEADER',
        'CONTENT_TYPE',
        'HTTPS',
        'ORIG_PATH_INFO',
        'PATH_INFO',
        'PHP_AUTH_PW',
        'PHP_SELF',
        'QUERY_STRING',
        'REDIRECT_STATUS',
        'REMOTE_ADDR',
        'REQUEST_URI',
        'SCRIPT_FILENAME',
        'SERVER_NAME',
        'SSL_CLIENT_S_DN',
        'REDIRECT_QUERY_STRING',
        'REDIRECT_REDIRECT_HTTP_X',
        'REDIRECT_REDIRECT_URL',
        'REDIRECT_URL',
        'REMOTE_TOUCH_T',
        'SERVER_TOUCH_T',
        'ORIG_TOUCH_T',
        'REDIRECT_URI',
        'REQUEST_TIMEOUT',
        'SCRIPT_TOUCH_T',
    ];

    /** @var array<array-key, mixed> */
    private array $env;
    /** @var array<array-key, mixed> */
    private array $server;
    /** @var array<string, string|false> */
    private array $process = [];
    private string $project;

    protected function setUp(): void
    {
        $this->env = $_ENV;
        $this->server = $_SERVER;
        foreach (self::VARIABLES as $name) {
            $this->process[$name] = getenv($name, true);
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
        $this->project = sys_get_temp_dir() . '/touch-env-' . bin2hex(random_bytes(6));
        mkdir($this->project);
    }

    protected function tearDown(): void
    {
        $_ENV = $this->env;
        $_SERVER = $this->server;
        foreach ($this->process as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        foreach (glob("{$this->project}/cache/*") ?: [] as $file) {
            unlink($file);
        }
        if (is_dir("{$this->project}/cache")) {
            rmdir("{$this->project}/cache");
        }
        foreach (glob("{$this->project}/*") ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->project);
    }

    private function app(string $yaml): Application
    {
        file_put_contents("{$this->project}/config.yml", $yaml);
        return Application::create(new Kernel($this->project));
    }

    #[Test]
    public function variables_are_replaced_in_any_text_of_the_config(): void
    {
        $_ENV['TOUCH_T_HOST'] = 'db.internal';
        $_ENV['TOUCH_T_PASSWORD'] = '123456';

        $app = $this->app(<<<'YAML'
            env: testing
            whole: ${TOUCH_T_PASSWORD}
            url: mysql://${TOUCH_T_HOST}:${TOUCH_T_PORT_NOT_SET:-3306}/app
            nested:
              deep:
                host: "${TOUCH_T_HOST}"
                list:
                  - ${TOUCH_T_HOST}
                  - flow: ["${TOUCH_T_PASSWORD}", 7, true, null]
            "${TOUCH_T_HOST}": key
            dotted.key: ${TOUCH_T_HOST}
            YAML);

        $this->assertSame('123456', $app->config('whole'));
        $this->assertSame('mysql://db.internal:3306/app', $app->config('url'));
        $this->assertSame(
            ['host' => 'db.internal', 'list' => ['db.internal', ['flow' => ['123456', 7, true, null]]]],
            $app->config('nested.deep'),
        );
        $all = $app->config('*');
        $this->assertSame('key', $all['${TOUCH_T_HOST}']);
        $this->assertSame('db.internal', $all['dotted.key']);
    }

    public static function defaults(): array
    {
        return [
            'missing' => [null, '${TOUCH_T_HOST:-fallback}', 'fallback'],
            'empty' => ['', '${TOUCH_T_HOST:-fallback}', 'fallback'],
            'set' => ['real', '${TOUCH_T_HOST:-fallback}', 'real'],
            'empty default' => [null, 'a${TOUCH_T_HOST:-}b', 'ab'],
            'default with dollar and colons' => [null, '${TOUCH_T_HOST:-pa$$word:-x}', 'pa$$word:-x'],
            'empty without a default' => ['', 'a${TOUCH_T_HOST}b', 'ab'],
            'value is not read again' => ['${TOUCH_T_MISSING}', '${TOUCH_T_HOST}', '${TOUCH_T_MISSING}'],
        ];
    }

    #[Test]
    #[DataProvider('defaults')]
    public function default_values(?string $value, string $text, string $expected): void
    {
        if ($value !== null) {
            $_ENV['TOUCH_T_HOST'] = $value;
        }

        $this->assertSame($expected, $this->app("env: testing\nvalue: '{$text}'\n")->config('value'));
    }

    public static function literals(): array
    {
        return [
            'escaped' => ['$${TOUCH_T_HOST}', '${TOUCH_T_HOST}'],
            'escaped with default' => ['$${TOUCH_T_HOST:-x}', '${TOUCH_T_HOST:-x}'],
            'escaped and not closed' => ['a$${', 'a${'],
            'dollar and then a variable' => ['$$${TOUCH_T_HOST}', '$real'],
            'two literal dollars' => ['$$$${TOUCH_T_HOST}', '$${TOUCH_T_HOST}'],
            'dollars without braces' => ['pa$$word $TOUCH_T_HOST $', 'pa$$word $TOUCH_T_HOST $'],
            'braces without dollars' => ['/users/{id}', '/users/{id}'],
        ];
    }

    #[Test]
    #[DataProvider('literals')]
    public function literal_dollars(string $text, string $expected): void
    {
        $_ENV['TOUCH_T_HOST'] = 'real';

        $this->assertSame($expected, $this->app("env: testing\nvalue: '{$text}'\n")->config('value'));
    }

    public static function invalidReferences(): array
    {
        return [
            'not closed' => ['secret${TOUCH_T_HOST'],
            'empty' => ['secret${}'],
            'name starting with a digit' => ['secret${1A}'],
            'name with a dash' => ['secret${TOUCH-HOST}'],
            'other operator' => ['secret${TOUCH_T_HOST-x}'],
            'spaces' => ['secret${ TOUCH_T_HOST }'],
            'nested default' => ['secret${TOUCH_T_HOST:-${TOUCH_T_PASSWORD}}'],
            'brace in the default' => ['secret${TOUCH_T_HOST:-{x}}'],
        ];
    }

    #[Test]
    #[DataProvider('invalidReferences')]
    public function a_reference_that_is_not_well_written_stops_the_application(string $text): void
    {
        $_ENV['TOUCH_T_HOST'] = 'real';

        try {
            $this->app("env: testing\ndatabases:\n  mysql:\n    password: '{$text}'\n");
            $this->fail('No exception');
        } catch (InvalidConfigException $exception) {
            $this->assertStringContainsString("'databases.mysql.password'", $exception->getMessage());
            $this->assertStringNotContainsString('secret', $exception->getMessage());
        }
    }

    #[Test]
    public function a_missing_variable_is_named_with_its_key_and_no_value(): void
    {
        $_ENV['TOUCH_T_PASSWORD'] = 'hunter2';

        try {
            $this->app("env: testing\nhosts:\n  - a\n  - secret-\${TOUCH_T_PASSWORD}-\${TOUCH_T_MISSING}\n");
            $this->fail('No exception');
        } catch (InvalidConfigException $exception) {
            $this->assertSame(
                "Environment variable 'TOUCH_T_MISSING' is not set, and config 'hosts.1' needs it",
                $exception->getMessage(),
            );
        }
    }

    #[Test]
    public function variables_come_from_env_server_and_the_process(): void
    {
        $yaml = "env: testing\nvalue: \${TOUCH_T_HOST}\n";

        putenv('TOUCH_T_HOST=process');
        $this->assertSame('process', $this->app($yaml)->config('value'));

        $_SERVER['TOUCH_T_HOST'] = 'server';
        $this->assertSame('server', $this->app($yaml)->config('value'));

        $_ENV['TOUCH_T_HOST'] = 'env';
        $this->assertSame('env', $this->app($yaml)->config('value'));
    }

    #[Test]
    public function a_server_value_that_is_not_text_is_skipped(): void
    {
        $_SERVER['TOUCH_T_HOST'] = ['an', 'array'];
        putenv('TOUCH_T_HOST=process');

        $this->assertSame('process', $this->app("env: testing\nvalue: \${TOUCH_T_HOST}\n")->config('value'));
    }

    public static function namesOfTheRequest(): array
    {
        $names = [
            'HTTP_TOUCH_T_HEADER',
            'CONTENT_TYPE',
            'HTTPS',
            'ORIG_PATH_INFO',
            'PATH_INFO',
            'PHP_AUTH_PW',
            'PHP_SELF',
            'QUERY_STRING',
            'REDIRECT_QUERY_STRING',
            'REDIRECT_REDIRECT_HTTP_X',
            'REDIRECT_REDIRECT_URL',
            'REDIRECT_STATUS',
            'REDIRECT_URL',
            'REMOTE_ADDR',
            'REQUEST_URI',
            'SCRIPT_FILENAME',
            'SERVER_NAME',
            'SSL_CLIENT_S_DN',
        ];

        return array_combine($names, array_map(fn(string $name): array => [$name], $names));
    }

    #[Test]
    #[DataProvider('namesOfTheRequest')]
    public function a_name_of_the_request_is_not_read_from_env_or_server(string $name): void
    {
        $_ENV[$name] = 'from the client';
        $_SERVER[$name] = 'from the client';

        $this->assertSame('none', $this->app("env: testing\nvalue: \${{$name}:-none}\n")->config('value'));
    }

    #[Test]
    #[DataProvider('namesOfTheRequest')]
    public function a_name_of_the_request_is_read_from_the_environment_of_the_process(string $name): void
    {
        $_ENV[$name] = 'from the client';
        $_SERVER[$name] = 'from the client';
        putenv("{$name}=process");

        $this->assertSame('process', $this->app("env: testing\nvalue: \${{$name}}\n")->config('value'));
    }

    #[Test]
    public function a_missing_name_of_the_request_says_where_it_is_read_from(): void
    {
        $_ENV['QUERY_STRING'] = 'from the client';

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            "Environment variable 'QUERY_STRING' is not set (it is a name of the request, only read from the "
            . "environment of the process), and config 'value' needs it",
        );

        $this->app("env: testing\nvalue: \${QUERY_STRING}\n");
    }

    public static function namesOfTheApplication(): array
    {
        $names = [
            'REMOTE_TOUCH_T',
            'SERVER_TOUCH_T',
            'ORIG_TOUCH_T',
            'REDIRECT_URI',
            'REQUEST_TIMEOUT',
            'SCRIPT_TOUCH_T',
        ];

        return array_combine($names, array_map(fn(string $name): array => [$name], $names));
    }

    #[Test]
    #[DataProvider('namesOfTheApplication')]
    public function a_name_that_only_looks_like_one_of_the_request_is_read(string $name): void
    {
        $yaml = "env: testing\nvalue: \${{$name}}\n";

        $_SERVER[$name] = 'server';
        $this->assertSame('server', $this->app($yaml)->config('value'));

        $_ENV[$name] = 'env';
        $this->assertSame('env', $this->app($yaml)->config('value'));
    }

    public static function quotedBooleans(): array
    {
        return ['true' => ['"true"', true], 'false' => ['"False"', false]];
    }

    #[Test]
    #[DataProvider('quotedBooleans')]
    public function debug_accepts_a_quoted_boolean_without_a_variable(string $yaml, bool $expected): void
    {
        $this->assertSame($expected, $this->app("env: testing\ndebug: {$yaml}\n")->config('debug'));
    }

    #[Test]
    public function env_and_debug_come_from_variables(): void
    {
        $_ENV['TOUCH_T_ENV'] = 'production';
        $_ENV['TOUCH_T_DEBUG'] = 'TRUE';
        $yaml = "env: \${TOUCH_T_ENV}\ndebug: \${TOUCH_T_DEBUG}\n";

        $app = $this->app($yaml);

        $this->assertSame('production', $app->config('env'));
        $this->assertTrue($app->config('debug'));

        $_ENV['TOUCH_T_DEBUG'] = 'False';
        $this->assertFalse($this->app($yaml)->config('debug'));
    }

    public static function notBooleans(): array
    {
        return [['1'], ['0'], ['yes'], [''], [' true']];
    }

    #[Test]
    #[DataProvider('notBooleans')]
    public function debug_accepts_no_other_text(string $value): void
    {
        $_ENV['TOUCH_T_DEBUG'] = $value;

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage("Config 'debug' must be true or false");

        $this->app("env: testing\ndebug: \${TOUCH_T_DEBUG}\n");
    }

    #[Test]
    public function the_files_of_definitions_can_come_from_a_variable(): void
    {
        file_put_contents("{$this->project}/definitions.php", "<?php\nreturn ['name' => 'from file'];\n");

        $app = $this->app("env: testing\ndefinitions:\n  - \${TOUCH_T_MISSING:-definitions.php}\n");

        $this->assertSame('from file', $app->getContainer()->get('name'));
    }

    #[Test]
    public function a_compiled_container_sees_a_variable_that_changes(): void
    {
        file_put_contents("{$this->project}/config.yml", "env: testing\nname: \${TOUCH_T_HOST}\n");
        $class = 'CompiledContainer' . bin2hex(random_bytes(6));
        $build = function (string $value) use ($class): Application {
            $_ENV['TOUCH_T_HOST'] = $value;
            $kernel = new Kernel($this->project);
            $kernel->getBuilder()->enableCompilation("{$this->project}/cache", $class);
            $app = Application::create($kernel);
            $app->route()->get('/name', fn(): array => ['name' => $app->config('name')]);
            return $app;
        };

        $first = $build('first');
        $written = fileinode("{$this->project}/cache/{$class}.php");
        $second = $build('second');
        clearstatcache();

        $this->assertSame($written, fileinode("{$this->project}/cache/{$class}.php"));
        $this->assertSame('first', $first->config('name'));
        $this->assertInstanceOf($class, $second->getContainer());
        $this->assertSame(
            '{"name":"second"}',
            (string) $second->handle(new ServerRequest('GET', '/name'))->getBody(),
        );
    }
}
