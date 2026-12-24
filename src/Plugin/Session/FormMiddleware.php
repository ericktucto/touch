<?php

namespace Touch\Plugin\Session;

use InvalidArgumentException;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Touch\Http\AcceptHeader;
use Touch\Http\Response;
use Touch\Http\ValidationException;

/**
 * For the routes and groups with HTML forms. When one throws a ValidationException, the client prefers HTML and the
 * method is not GET, HEAD, OPTIONS or TRACE, it answers `303` to the form, which finds the errors and the values sent
 * in PreviousForm. Otherwise the exception goes on, and answers `422` as usual. It needs SessionProvider.
 *
 * The `_token` field and the fields with `password` in their name are never saved.
 *
 * @api
 */
final class FormMiddleware implements MiddlewareInterface
{
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS', 'TRACE'];

    /**
     * @param string|null $to Path of the form, when it is not the URL it is sent to. It must be local: it starts with
     *        one `/`.
     * @param list<string> $except Names of other fields that must not be saved, at any level.
     * @throws InvalidArgumentException if `$to` is not a local path
     */
    public function __construct(private readonly ?string $to = null, private readonly array $except = [])
    {
        // Browsers read `/\` as `//`, which starts the name of another host.
        if ($to !== null && preg_match('~^/(?![/\\\\])[^\x00-\x1F\x7F]*$~D', $to) !== 1) {
            throw new InvalidArgumentException(
                'FormMiddleware needs a local path to go back to, such as /users/create, got ' . var_export($to, true),
            );
        }
    }

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $form = $request->getAttribute(PreviousForm::class);
        if (!$form instanceof PreviousForm) {
            throw new LogicException(
                'FormMiddleware needs the sessions plugin: register Touch\Plugin\Session\SessionProvider',
            );
        }
        try {
            return $handler->handle($request);
        } catch (ValidationException $exception) {
            if (
                in_array($request->getMethod(), self::SAFE_METHODS, true)
                || !AcceptHeader::prefersHtml($request->getHeaderLine('Accept'))
            ) {
                throw $exception;
            }
            $body = $request->getParsedBody();
            $form->remember($exception->errors(), is_array($body) ? $this->withoutSensitive($body) : []);

            return Response::redirect($this->to ?? $this->pathOf($request), 303);
        }
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array<array-key, mixed>
     */
    private function withoutSensitive(array $input): array
    {
        $kept = [];
        foreach ($input as $name => $value) {
            $field = (string) $name;
            if ($field === '_token' || stripos($field, 'password') !== false || in_array($field, $this->except, true)) {
                continue;
            }
            $kept[$name] = is_array($value) ? $this->withoutSensitive($value) : $value;
        }
        return $kept;
    }

    /** The path and query of the request, never its host. */
    private function pathOf(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();
        // A path such as `//evil.com/x` would lead to that host.
        $path = '/' . ltrim($uri->getPath(), '/\\');
        $query = $uri->getQuery();

        return $query === '' ? $path : "{$path}?{$query}";
    }
}
