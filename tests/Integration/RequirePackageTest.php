<?php

namespace Touch\Tests\Integration;

use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\Test;
use Touch\Core\Contracts\AbstractServiceProvider;
use Touch\Core\Kernel;
use Touch\Exceptions\MissingPackageException;

class RequirePackageTest extends TestCase
{
    private function kernelRequiring(string $class, bool $dev = false): Kernel
    {
        $provider = new class ($class, $dev) extends AbstractServiceProvider {
            public function __construct(private string $class, private bool $dev) {}

            #[\Override]
            public function register(ContainerBuilder $builder): void
            {
                $this->requirePackage($this->class, 'vendor/missing', $this->dev);
            }
        };
        return (new Kernel(__DIR__ . '/Fixtures'))->addProvider($provider);
    }

    #[Test]
    public function missing_package_throws(): void
    {
        $this->expectException(MissingPackageException::class);
        $this->expectExceptionMessageMatches('/composer require vendor\/missing/');
        $this->kernelRequiring('Touch\\Nope\\Missing')->build();
    }

    #[Test]
    public function missing_dev_package_suggests_a_dev_install(): void
    {
        $this->expectException(MissingPackageException::class);
        $this->expectExceptionMessageMatches('/composer require --dev vendor\/missing$/');
        $this->kernelRequiring('Touch\\Nope\\Missing', dev: true)->build();
    }

    #[Test]
    public function installed_package_does_not_throw(): void
    {
        $kernel = $this->kernelRequiring(Kernel::class);
        $kernel->build();
        $this->assertNotNull($kernel->getContainer());
    }
}
