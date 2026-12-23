<?php

namespace Touch\Plugin\Twig;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;
use Touch\Http\HtmlErrorRenderer;
use Twig\Environment;

/**
 * The error pages of TwigProvider: `errors/<status>.twig`, `errors/error.twig` or, without them, the template of
 * Touch in Resources.
 *
 * @internal
 */
final class ErrorPages implements HtmlErrorRenderer
{
    private const string FALLBACK = __DIR__ . '/Resources/error.twig';

    // The container and not the Environment: this renderer is built on every request, and building the Environment
    // throws if the views directory does not exist, which would break also the requests without errors.
    public function __construct(private readonly ContainerInterface $container) {}

    #[\Override]
    public function render(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $problem,
        Throwable $exception,
    ): ResponseInterface {
        $twig = $this->container->get(Environment::class);
        // All of them always defined, for the `strict_variables` option of Twig.
        $variables = [
            'status' => $response->getStatusCode(),
            'title' => $problem['title'] ?? '',
            'detail' => $problem['detail'] ?? null,
            'errors' => $problem['errors'] ?? [],
            'exception' => $problem['exception'] ?? null,
        ];
        $response->getBody()->write($this->draw($twig, $response->getStatusCode(), $variables));

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /** @param array<string, mixed> $variables */
    private function draw(Environment $twig, int $status, array $variables): string
    {
        foreach (["errors/{$status}.twig", 'errors/error.twig'] as $name) {
            if ($twig->getLoader()->exists($name)) {
                return $twig->render($name, $variables);
            }
        }
        // As a string template, so that the loader of the application is not touched.
        return $twig->createTemplate((string) file_get_contents(self::FALLBACK))->render($variables);
    }
}
