<?php

namespace Touch\Tests\Plugin\Eloquent;

use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Touch\Core\Kernel;
use Touch\Plugin\Eloquent\EloquentProvider;
use Touch\Tests\Plugin\Fixtures\Eloquent\User;

class EloquentProviderTest extends TestCase
{
    protected function tearDown(): void
    {
        Model::unsetConnectionResolver();
    }

    private function fixture(string $name): string
    {
        return __DIR__ . "/../Fixtures/eloquent-{$name}.yml";
    }

    private function buildKernel(string $fixture, bool $withProvider = true): Kernel
    {
        $kernel = new Kernel($this->fixture($fixture));
        if ($withProvider) {
            $kernel->addProvider(new EloquentProvider());
        }
        $kernel->build();
        return $kernel;
    }

    private function resolver(string $fixture): ConnectionResolverInterface
    {
        return $this->buildKernel($fixture)->getContainer()->get(ConnectionResolverInterface::class);
    }

    #[Test]
    public function boot_gives_models_the_container_resolver(): void
    {
        $container = $this->buildKernel('sqlite-memory')->getContainer();
        $this->assertInstanceOf(Manager::class, $container->get(Manager::class));
        $this->assertSame($container->get(ConnectionResolverInterface::class), Model::getConnectionResolver());
    }

    #[Test]
    #[RequiresPhpExtension('pdo_sqlite')]
    public function models_work_against_sqlite_memory(): void
    {
        $container = $this->buildKernel('sqlite-memory')->getContainer();
        $container->get(ConnectionResolverInterface::class)->connection()
            ->statement('create table users (id integer primary key autoincrement, name varchar)');

        User::create(['name' => 'erick']);

        $this->assertSame(1, User::query()->count());
        $this->assertSame('erick', User::query()->where('name', 'erick')->first()->name);
    }

    #[Test]
    public function default_is_the_first_connection(): void
    {
        $this->assertSame('first', $this->resolver('first-default')->getDefaultConnection());
    }

    #[Test]
    public function default_key_selects_the_connection(): void
    {
        $this->assertSame('second', $this->resolver('explicit-default')->getDefaultConnection());
    }

    #[Test]
    public function unknown_default_fails_when_building_the_kernel(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("'nope'");
        $this->buildKernel('unknown-default');
    }

    #[Test]
    public function numeric_default_selects_the_connection(): void
    {
        $this->assertSame('1', $this->resolver('numeric-default')->getDefaultConnection());
    }

    #[Test]
    public function a_numeric_first_connection_is_the_default_as_a_string(): void
    {
        $resolver = $this->resolver('numeric-first');

        $this->assertSame('0', $resolver->getDefaultConnection());
        $this->assertSame('1', $resolver->connection('1')->getName());
    }

    #[Test]
    public function sqlite_needs_a_path(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Database connection 'local' (sqlite) needs a 'path'");
        $this->buildKernel('sqlite-no-path');
    }

    #[Test]
    public function touch_keys_are_translated_for_mysql(): void
    {
        /** @var \Illuminate\Database\DatabaseManager $resolver */
        $resolver = $this->resolver('mysql');
        $connection = $resolver->connection('mysql');
        $this->assertSame('application', $connection->getConfig('database'));
        $this->assertSame('root', $connection->getConfig('username'));
        $this->assertSame('utf8mb4', $connection->getConfig('charset'));
        $this->assertSame('localhost', $connection->getConfig('host'));
    }

    #[Test]
    public function laravel_keys_and_explicit_charset_are_respected(): void
    {
        /** @var \Illuminate\Database\DatabaseManager $resolver */
        $resolver = $this->resolver('mysql-charset');
        $connection = $resolver->connection('mysql');
        $this->assertSame('application', $connection->getConfig('database'));
        $this->assertSame('laravel', $connection->getConfig('username'));
        $this->assertSame('latin1', $connection->getConfig('charset'));
    }

    #[Test]
    public function sqlite_relative_path_resolves_against_the_project_directory(): void
    {
        $resolver = $this->resolver('sqlite-paths');
        $this->assertSame(
            dirname($this->fixture('sqlite-paths')) . '/database.sqlite',
            $resolver->connection('relative')->getConfig('database'),
        );
        $this->assertSame(':memory:', $resolver->connection('memory')->getConfig('database'));
        $this->assertSame('/var/data/app.sqlite', $resolver->connection('absolute')->getConfig('database'));
    }

    #[Test]
    public function databases_key_is_required(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "EloquentProvider needs at least one connection in the 'databases' config key",
        );
        $this->buildKernel('no-databases');
    }

    #[Test]
    public function connection_needs_a_driver(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("'broken'");
        $this->buildKernel('no-driver');
    }

    #[Test]
    public function the_booleans_of_laravel_accept_the_text_of_a_variable(): void
    {
        /** @var \Illuminate\Database\DatabaseManager $resolver */
        $resolver = $this->resolver('env');
        $connection = $resolver->connection('mysql');

        $this->assertFalse($connection->getConfig('strict'));
        $this->assertTrue($connection->getConfig('sticky'));
        $this->assertSame('3306', $connection->getConfig('port'));
        $this->assertSame('', $connection->getConfig('password'));
    }

    #[Test]
    public function a_quoted_boolean_is_a_boolean_without_a_variable(): void
    {
        /** @var \Illuminate\Database\DatabaseManager $resolver */
        $resolver = $this->resolver('quoted-booleans');
        $connection = $resolver->connection('mysql');

        $this->assertFalse($connection->getConfig('strict'));
        $this->assertTrue($connection->getConfig('sticky'));
    }

    #[Test]
    public function without_provider_eloquent_is_not_in_the_core(): void
    {
        $container = $this->buildKernel('sqlite-memory', false)->getContainer();
        $this->assertNotContains(ConnectionResolverInterface::class, $container->getKnownEntryNames());
        $this->assertNotContains(Manager::class, $container->getKnownEntryNames());
        $this->assertNull(Model::getConnectionResolver());
    }
}
