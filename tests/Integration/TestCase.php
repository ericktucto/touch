<?php

namespace Touch\Tests\Integration;

use Helmich\JsonAssert\JsonAssertions;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Touch\Core\Kernel;

abstract class TestCase extends BaseTestCase
{
    use JsonAssertions;

    /** A kernel whose logger is silent, for tests that provoke 500s without testing the log. */
    protected function quietKernel(string $config): Kernel
    {
        $kernel = new Kernel($config);
        $kernel->getBuilder()->addDefinitions([LoggerInterface::class => new NullLogger()]);
        return $kernel;
    }
}
