<?php

namespace Touch\Plugin\Clockwork;

use Clockwork\Support\Vanilla\ClockworkMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Clockwork's PSR-15 middleware with two fixes for its web interface: the path must match exactly (Clockwork's own
 * pattern has no end anchor, so it would also take an application route such as `/clockworkfoo`), and the HTML
 * page gets its content type (Clockwork 5.3 sends it without one).
 *
 * @internal
 */
final class Middleware extends ClockworkMiddleware
{
    #[\Override]
    protected function handleWebRequest(ServerRequestInterface $request): ?ResponseInterface
    {
        $web = $this->clockwork->getConfig()['web']['enable'];
        $path = is_string($web) ? $web : '/clockwork';

        if (!$this->handleRouting) {
            return null;
        }
        if (!preg_match('#^' . preg_quote($path, '#') . '(/.*)?$#', $request->getUri()->getPath())) {
            return null;
        }

        $response = $this->clockwork->usePsrMessage($request, $this->prepareResponse())->returnWeb();
        if (!$response instanceof ResponseInterface) {
            return null;
        }
        return $response->hasHeader('Content-Type')
            ? $response
            : $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
