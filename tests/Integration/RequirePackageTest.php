<?php

namespace Touch\Tests\Integration;

use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\Test;
use Touch\Core\Contracts\AbstractServiceProvider;
use Touch\Core\Kernel;
use Touch\Exceptions\MissingPackageException;

class RequirePackageTest extends TestCase
{
    private function kernelRequiring(string $class): Kernel
    {
        $provider = new class ($class) extends AbstractServiceProvider {
            public function __construct(private string $class) {}

            #[\Override]
            public function register(ContainerBuilder $builder): void
            {
                $this->requirePackage($this->class, 'vendor/missing');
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
    public function installed_package_does_not_throw(): void
    {
        $kernel = $this->kernelRequiring(Kernel::class);
        $kernel->build();
        $this->assertNotNull($kernel->getContainer());
    }
}
