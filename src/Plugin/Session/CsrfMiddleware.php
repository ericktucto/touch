<?php

namespace Touch\Plugin\Session;

use League\Route\Http\Exception\ForbiddenException;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * CSRF protection for the routes and groups with forms. Every method but GET, HEAD, OPTIONS and TRACE needs the token
 * of the session, in the `X-CSRF-Token` header or the `_token` field, or it answers 403. It needs SessionProvider.
 *
 * @api
 */
final class CsrfMiddleware implements MiddlewareInterface
{
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS', 'TRACE'];

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $token = $request->getAttribute(CsrfToken::class);
        if (!$token instanceof CsrfToken) {
            throw new LogicException(
                'CsrfMiddleware needs the sessions plugin: register Touch\Plugin\Session\SessionProvider',
            );
        }
        if (!in_array($request->getMethod(), self::SAFE_METHODS, true) && !$token->isValid($this->sent($request))) {
            throw new ForbiddenException('The CSRF token is missing or invalid');
        }
        return $handler->handle($request);
    }

    private function sent(ServerRequestInterface $request): string
    {
        $header = $request->getHeaderLine('X-CSRF-Token');
        if ($header !== '') {
            return $header;
        }
        $body = $request->getParsedBody();
        $field = is_array($body) ? ($body['_token'] ?? '') : '';

        return is_string($field) ? $field : '';
    }
}
