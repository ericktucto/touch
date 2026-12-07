<?php

namespace Touch;

use DI\Container;
use Lune\Http\Emitter\ResponseEmitter as Emitter;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Touch\Core\Contracts\TerminableProvider;
use Touch\Core\Kernel;
use Touch\Http\Router;

class Application
{
    protected Kernel $kernel;

    public function __construct(
        protected Router $router,
        protected ServerRequestInterface $server,
    ) {}

    /**
     * @template T1
     * @return T1
     */
    public function config(?string $key = null, $default = null)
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
        $kernel->getContainer()->get('config');

        /** @var Application $app */
        $app = $kernel->getContainer()->make(Application::class);
        $app->kernel = $kernel;
        return $app;
    }

    public function getContainer(): Container
    {
        return $this->kernel->getContainer();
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
        foreach ($this->kernel->getProviders() as $provider) {
            if ($provider instanceof TerminableProvider) {
                $provider->terminate($request, $response);
            }
        }
    }

    public function run()
    {
        // send response
        // TODO: METHOD_NOT_ALLOWED
        $response = $this->router->handle($this->server);
        (new Emitter())->emit($response);
        $this->terminate($this->server, $response);
    }
}
