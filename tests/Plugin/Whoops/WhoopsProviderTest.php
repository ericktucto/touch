<?php

namespace Touch\Tests\Plugin\Whoops;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Touch\Core\Kernel;
use Touch\Plugin\Whoops\WhoopsProvider;
use Whoops\Handler\PrettyPageHandler;
use Whoops\Run;

class WhoopsProviderTest extends TestCase
{
    private function activeExceptionHandler(): mixed
    {
        $previous = set_exception_handler(fn() => null);
        restore_exception_handler();
        return $previous;
    }

    private function activeErrorHandler(): mixed
    {
        $previous = set_error_handler(fn() => true);
        restore_error_handler();
        return $previous;
    }

    private function buildKernel(string $fixture): Kernel
    {
        $kernel = (new Kernel(__DIR__ . "/../Fixtures/{$fixture}.yml"))->addProvider(new WhoopsProvider());
        $kernel->build();
        return $kernel;
    }

    private function build(string $fixture): Run
    {
        /** @var Run $run */
        $run = $this->buildKernel($fixture)->getContainer()->get(Run::class);
        return $run;
    }

    // Run::register() also adds a shutdown function that unregister() cannot remove; it does nothing once
    // the Run is unregistered.
    #[Test]
    public function registers_whoops_in_local_by_default_debug(): void
    {
        $run = $this->build('local');
        try {
            $this->assertSame([$run, Run::EXCEPTION_HANDLER], $this->activeExceptionHandler());
            $this->assertSame([$run, Run::ERROR_HANDLER], $this->activeErrorHandler());
        } finally {
            $run->unregister();
        }
    }

    #[Test]
    public function registers_whoops_with_debug_outside_local(): void
    {
        $run = $this->build('testing-debug');
        try {
            $this->assertSame([$run, Run::EXCEPTION_HANDLER], $this->activeExceptionHandler());
        } finally {
            $run->unregister();
        }
    }

    #[Test]
    #[RunInSeparateProcess]
    public function does_not_load_whoops_without_debug(): void
    {
        $this->buildKernel('production');
        $this->assertFalse(class_exists(Run::class, false), 'filp/whoops must not be loaded without debug');
    }

    #[Test]
    public function does_not_register_whoops_in_production(): void
    {
        $run = $this->build('production');
        try {
            $this->assertNotSame([$run, Run::EXCEPTION_HANDLER], $this->activeExceptionHandler());
        } finally {
            $run->unregister();
        }
    }

    #[Test]
    public function container_run_has_pretty_page_handler(): void
    {
        $run = $this->build('production');
        $this->assertContainsOnlyInstancesOf(PrettyPageHandler::class, $run->getHandlers());
        $this->assertNotEmpty($run->getHandlers());
    }
}
