<?php

namespace Touch\Http;

use GuzzleHttp\Psr7\Response as GuzzleResponse;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * CORS: lets the pages of other origins call the application from a browser. Add it with Router::wrap(), not with
 * middleware(), so that the 404, 405 and 500 responses have its headers too.
 *
 * It answers the preflight of an allowed origin itself, with a 204, before the router and its middleware: a preflight
 * never carries credentials. The one of another origin goes on to the router and gets no CORS headers.
 *
 * With `'*'` every response has `Access-Control-Allow-Origin: *`, also to a request without `Origin`, so that a cache
 * never keeps one without it. With a list, every response has `Vary: Origin`.
 *
 * The `null` origin (sandboxed iframes, `file:` pages...) is allowed only by the literal `'null'` in the list, or by
 * `'*'`. Any website can send it from a sandboxed iframe, so it cannot be listed with `credentials`.
 *
 * @api
 */
final class CorsMiddleware implements MiddlewareInterface
{
    /** As the only item: any origin, or the methods or headers that the preflight asks for. */
    private const string ANY = '*';

    /** A browser leaves the default port out of the Origin header. */
    private const array DEFAULT_PORTS = ['ftp' => 21, 'http' => 80, 'https' => 443, 'ws' => 80, 'wss' => 443];

    private readonly bool $anyOrigin;

    /**
     * @param array<string> $origins exact origins (`scheme://host[:port]`), or `['*']`
     * @param array<string> $methods the methods allowed in the preflight; `['*']` allows the one it asks for
     * @param array<string> $headers the request headers allowed in the preflight; `['*']` allows those it asks for
     * @param array<string> $exposedHeaders the response headers that JavaScript can read, besides the safelisted ones
     * @param bool $credentials whether the browser can send cookies and HTTP authentication
     * @param int|null $maxAge seconds a browser can keep the answer to a preflight; null sends nothing
     *
     * @throws InvalidArgumentException if an origin is not well written, there are none, `'*'` or `'null'` goes with
     *         `credentials`, or `maxAge` is negative
     */
    public function __construct(
        private readonly array $origins,
        private readonly array $methods = [self::ANY],
        private readonly array $headers = [self::ANY],
        private readonly array $exposedHeaders = [],
        private readonly bool $credentials = false,
        private readonly ?int $maxAge = null,
    ) {
        if ($origins === []) {
            throw new InvalidArgumentException('CORS needs at least one origin');
        }
        $this->anyOrigin = in_array(self::ANY, $origins, true);
        if ($this->anyOrigin) {
            if (count($origins) > 1) {
                throw new InvalidArgumentException("CORS origin '*' cannot be listed with other origins");
            }
            if ($credentials) {
                throw new InvalidArgumentException(
                    "CORS origin '*' cannot be used with credentials: list the origins that can send them",
                );
            }
        } else {
            if ($credentials && in_array('null', $origins, true)) {
                throw new InvalidArgumentException(
                    "CORS origin 'null' cannot be used with credentials: any website can send it",
                );
            }
            foreach ($origins as $origin) {
                self::assertOrigin($origin);
            }
        }
        if ($maxAge !== null && $maxAge < 0) {
            throw new InvalidArgumentException("CORS maxAge cannot be negative, got {$maxAge}");
        }
    }

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $origin = $request->getHeaderLine('Origin');
        $allowed = $this->anyOrigin
            || ($request->hasHeader('Origin') && in_array($origin, $this->origins, true));

        if (
            $allowed
            && $request->hasHeader('Origin')
            && $request->getMethod() === 'OPTIONS'
            && $request->hasHeader('Access-Control-Request-Method')
        ) {
            return $this->preflight($request, $origin);
        }

        $response = $handler->handle($request);
        if ($allowed) {
            $response = $this->allow($response, $origin);
            if ($this->exposedHeaders !== []) {
                $response = $response->withHeader(
                    'Access-Control-Expose-Headers',
                    implode(', ', $this->exposedHeaders),
                );
            }
        }
        // Also without an allowed origin: a cache must not give this response to another one.
        return $this->anyOrigin ? $response : $this->varyByOrigin($response);
    }

    /** The route, the error handler or another CORS middleware may have it already. */
    private function varyByOrigin(ResponseInterface $response): ResponseInterface
    {
        foreach (explode(',', $response->getHeaderLine('Vary')) as $header) {
            if (strcasecmp(trim($header), 'Origin') === 0) {
                return $response;
            }
        }
        return $response->withAddedHeader('Vary', 'Origin');
    }

    private function preflight(ServerRequestInterface $request, string $origin): ResponseInterface
    {
        $response = $this->allow(new GuzzleResponse(204), $origin);
        $vary = $this->anyOrigin ? [] : ['Origin'];

        $methods = implode(', ', $this->methods);
        if ($this->methods === [self::ANY]) {
            $methods = $request->getHeaderLine('Access-Control-Request-Method');
            $vary[] = 'Access-Control-Request-Method';
        }
        $headers = implode(', ', $this->headers);
        if ($this->headers === [self::ANY]) {
            $headers = $request->getHeaderLine('Access-Control-Request-Headers');
            $vary[] = 'Access-Control-Request-Headers';
        }

        if ($methods !== '') {
            $response = $response->withHeader('Access-Control-Allow-Methods', $methods);
        }
        if ($headers !== '') {
            $response = $response->withHeader('Access-Control-Allow-Headers', $headers);
        }
        if ($this->maxAge !== null) {
            $response = $response->withHeader('Access-Control-Max-Age', (string) $this->maxAge);
        }
        return $vary === [] ? $response : $response->withHeader('Vary', implode(', ', $vary));
    }

    private function allow(ResponseInterface $response, string $origin): ResponseInterface
    {
        $response = $response->withHeader('Access-Control-Allow-Origin', $this->anyOrigin ? self::ANY : $origin);
        return $this->credentials ? $response->withHeader('Access-Control-Allow-Credentials', 'true') : $response;
    }

    /**
     * An origin is compared as text with the Origin header, so it has to be written as a browser serializes it
     * (https://html.spec.whatwg.org/multipage/browsers.html#ascii-serialisation-of-an-origin): otherwise it would
     * never match, and it would be hard to see why.
     */
    private static function assertOrigin(mixed $origin): void
    {
        if ($origin === 'null') {
            return;
        }
        if (!is_string($origin)) {
            throw new InvalidArgumentException('A CORS origin must be a string, got ' . get_debug_type($origin));
        }
        $problem = self::originProblem($origin);
        if ($problem !== null) {
            throw new InvalidArgumentException("Invalid CORS origin '{$origin}': {$problem}");
        }
    }

    private static function originProblem(string $origin): ?string
    {
        if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $origin, $match) !== 1) {
            return 'it has no scheme (scheme://host[:port])';
        }
        $authority = substr($origin, strlen($match[0]));
        if (strpbrk($authority, '/?#') !== false) {
            return 'an origin has no path, query or fragment, and no trailing /';
        }
        if (str_contains($authority, '@')) {
            return 'an origin has no user or password';
        }
        if (str_contains($authority, '*')) {
            return "patterns are not supported: list each origin, or use ['*']";
        }
        if (strtolower($origin) !== $origin) {
            return 'the scheme and the host must be lowercase';
        }
        $pattern = '#^([a-z][a-z0-9+.\-]*)://(\[[0-9a-f:]+\]|[a-z0-9_.\-]+)(?::(0|[1-9][0-9]{0,4}))?$#D';
        if (preg_match($pattern, $origin, $parts) !== 1) {
            return 'it is not scheme://host[:port] (write an international domain in its xn-- form)';
        }
        $port = isset($parts[3]) ? (int) $parts[3] : null;
        if ($port !== null && $port > 65535) {
            return 'the port is out of range';
        }
        if ($port !== null && $port === (self::DEFAULT_PORTS[$parts[1]] ?? null)) {
            return 'a browser leaves out the default port';
        }
        return null;
    }
}
