<?php

namespace Touch;

use DI\Container;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Touch\Core\Contracts\TerminableProvider;
use Touch\Core\Kernel;
use Touch\Http\ResponseEmitter;
use Touch\Http\Router;

/**
 * The entry point of a Touch application: build it with Application::create() and call run() from the front
 * controller.
 *
 * @api
 */
final class Application
{
    private ?Kernel $kernel = null;

    /**
     * @internal Create the application with Application::create(): it makes this class through the container, and
     *           with `new` the application has no kernel.
     */
    public function __construct(
        private Router $router,
        private ServerRequestInterface $server,
    ) {}

    /**
     * @return ($key is null ? \Noodlehaus\Config : mixed)
     */
    public function config(?string $key = null, mixed $default = null): mixed
    {
        /** @var \Noodlehaus\Config $config */
        $config = $this->getContainer()->get("config");
        return match ($key) {
            null => $config,
            "*" => $config->all(),
            default => $config->get($key, $default),
        };
    }

    public static function create(Kernel $kernel): Application
    {
        $kernel->build();

        /** @var Application $app */
        $app = $kernel->getContainer()->make(Application::class);
        $app->kernel = $kernel;
        return $app;
    }

    public function getContainer(): Container
    {
        return $this->getKernel()->getContainer();
    }

    public function route(): Router
    {
        return $this->router;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->router->handle($request);
    }

    public function terminate(ServerRequestInterface $request, ResponseInterface $response): void
    {
        foreach ($this->getKernel()->getProviders() as $provider) {
            if ($provider instanceof TerminableProvider) {
                $provider->terminate($request, $response);
            }
        }
    }

    public function run(): void
    {
        $response = $this->router->handle($this->server);
        (new ResponseEmitter())->emit($response, $this->server->getMethod() !== 'HEAD');
        $this->terminate($this->server, $response);
    }

    /**
     * The kernel the application was created with, for tools to read its providers (getProviders()) and the settings
     * of its builder. It is already built: addProvider() and changing the builder throw a LogicException.
     *
     * @throws \LogicException if the application was made with `new` and has no kernel
     */
    public function getKernel(): Kernel
    {
        return $this->kernel ?? throw new \LogicException('Create the application with Application::create()');
    }
}
