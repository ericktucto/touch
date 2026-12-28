<?php

namespace Touch\Plugin\Twig;

use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use Stringable;
use Touch\Http\Router;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The Twig function `path(name, params)`: the path of the route with that name, with its query. The router is asked for
 * when the function is used, not when Twig is built.
 *
 * league/route's generateUrl() puts the parameters of the path as they are, so they are encoded here: a `/`, a `?` or a
 * space would change the URL. The `/` stay in a value that the pattern of its parameter matches, as with `{file:.+}`.
 *
 * @internal
 */
final class RouteExtension extends AbstractExtension
{
    public function __construct(private readonly ContainerInterface $container) {}

    #[\Override]
    public function getFunctions(): array
    {
        return [new TwigFunction('path', $this->path(...))];
    }

    /**
     * @param array<string, mixed> $params
     * @throws InvalidArgumentException if there is no route with that name, or a parameter of its path is missing or
     *         is not a text nor a number
     */
    private function path(string $name, array $params = []): string
    {
        /** @var Router $router */
        $router = $this->container->get(Router::class);

        preg_match_all('/\{([^}:]+)(?::([^}]+))?\}/', $router->getNamedRoute($name)->getPath(), $placeholders);
        foreach ($placeholders[1] as $at => $placeholder) {
            if (array_key_exists($placeholder, $params)) {
                $params[$placeholder] = self::encode($placeholder, $params[$placeholder], $placeholders[2][$at]);
            }
        }
        $path = $router->generateUrl($name, $params);

        // `//host` would be a link to another site, which a parameter that keeps its slashes could write.
        return str_starts_with($path, '//') ? '/%2F' . substr($path, 2) : $path;
    }

    private static function encode(string $name, mixed $value, string $pattern): string
    {
        if (!is_scalar($value) && !$value instanceof Stringable) {
            throw new InvalidArgumentException("The route parameter '{$name}' must be a text or a number");
        }
        $text = (string) $value;
        $encoded = rawurlencode($text);
        // The slashes stay when the route matches the value as it is, which only a pattern that takes them does.
        $takesSlashes = $pattern !== '' && preg_match('#^(?:' . str_replace('#', '\#', $pattern) . ')$#D', $text) === 1;

        return $takesSlashes ? str_replace('%2F', '/', $encoded) : $encoded;
    }
}
