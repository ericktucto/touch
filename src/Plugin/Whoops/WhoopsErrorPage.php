<?php

namespace Touch\Plugin\Whoops;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;
use Touch\Http\DebugErrorPage;
use Whoops\Handler\PrettyPageHandler;
use Whoops\Run;

/**
 * The 500s of the routes, drawn by the Run of the container: the same that handles the errors outside the router, so
 * the handlers of the application see both.
 *
 * @internal
 */
final class WhoopsErrorPage implements DebugErrorPage
{
    // The container, not the Run: building this object must not load filp/whoops, which may be missing when a provider
    // builds the router before WhoopsProvider::boot() has had the chance to say so.
    public function __construct(private readonly ContainerInterface $container) {}

    #[\Override]
    public function render(
        ServerRequestInterface $request,
        ResponseInterface $response,
        Throwable $exception,
    ): ResponseInterface {
        /** @var Run $run */
        $run = $this->container->get(Run::class);
        $html = $this->draw($run, $exception);
        if ($html === '') {
            throw new RuntimeException('No Whoops handler drew a page');
        }
        $response->getBody()->write($html);
        return $response;
    }

    /**
     * Runs the handlers without letting Whoops write the output, end the process or set the status of PHP, and leaves
     * the Run as it was for the errors outside the router.
     */
    private function draw(Run $run, Throwable $exception): string
    {
        $writeToOutput = $run->writeToOutput();
        $allowQuit = $run->allowQuit();
        $sendHttpCode = $run->sendHttpCode();
        $pages = [];
        foreach ($run->getHandlers() as $handler) {
            // PrettyPageHandler draws nothing under the CLI, where long running servers also handle requests.
            if ($handler instanceof PrettyPageHandler && !$handler->handleUnconditionally()) {
                $handler->handleUnconditionally(true);
                $pages[] = $handler;
            }
        }
        try {
            $run->writeToOutput(false);
            $run->allowQuit(false);
            $run->sendHttpCode(false);
            return $run->handleException($exception);
        } finally {
            $run->writeToOutput($writeToOutput);
            $run->allowQuit($allowQuit);
            $run->sendHttpCode($sendHttpCode);
            foreach ($pages as $handler) {
                $handler->handleUnconditionally(false);
            }
        }
    }
}
