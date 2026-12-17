<?php

namespace Touch\Plugin\Twig;

use Psr\Http\Message\ResponseInterface;
use Touch\Http\Response;
use Twig\Environment;

/**
 * Renders Twig views by dotted name: `users.index` renders `users/index.twig` and returns an HTML response.
 *
 * @api
 */
final class EngineTemplate
{
    public function __construct(private Environment $twig) {}

    /**
     * @param array<string, mixed> $data
     */
    public function render(string $view, array $data = []): ResponseInterface
    {
        $name = str_replace(".", "/", $view) . ".twig";
        $view = $this->twig->render($name, $data);
        return Response::html($view);
    }
}
