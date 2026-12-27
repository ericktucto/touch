<?php

namespace Touch\Http;

use League\Route\Http\Exception as HttpException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Turns uncaught exceptions into application/problem+json responses (RFC 9457). HTTP exceptions keep their status,
 * headers and message (as `detail`); a ValidationException also adds the `errors` member, always a JSON object, after
 * `detail`. Anything else becomes a generic 500 so internal details never leak, unless debug is enabled (then the
 * `exception` member is added). Only the 500s are logged.
 *
 * With an HtmlErrorRenderer, a client that prefers HTML gets the same members drawn as a page. A renderer that throws
 * is logged and the error answered as problem+json.
 *
 * With debug and a DebugErrorPage, a client that prefers HTML gets a 500 drawn by it instead. If it throws, it is
 * logged and the error follows the path above. Every response whose format depends on `Accept` carries `Vary: Accept`.
 *
 * @internal
 */
final class ThrowableHandler implements MiddlewareInterface
{
    private const string GENERIC_BODY = '{"type":"about:blank","title":"Internal Server Error","status":500}';

    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly bool $debug,
        private readonly LoggerInterface $logger,
        private readonly ?HtmlErrorRenderer $htmlErrorRenderer = null,
        private readonly ?DebugErrorPage $debugErrorPage = null,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (HttpException $exception) {
            return $this->httpError($request, $exception);
        } catch (Throwable $exception) {
            return $this->internalError($request, $exception);
        }
    }

    /**
     * The status line carries the standard phrase, never the exception message (it may hold anything and is not
     * encoded for headers). Encoded safely: invalid UTF-8 in the message makes a plain json_encode() return false.
     */
    private function httpError(ServerRequestInterface $request, HttpException $exception): ResponseInterface
    {
        $status = $exception->getStatusCode();
        $response = $this->responseFactory->createResponse($status);
        foreach ($exception->getHeaders() as $name => $value) {
            $response = $response->withAddedHeader($name, $value);
        }
        $body = $this->problem($response, $status);
        $message = $exception->getMessage();
        if ($message !== '' && $message !== ($body['title'] ?? null)) {
            $body['detail'] = $message;
        }
        if ($exception instanceof ValidationException) {
            $body['errors'] = $exception->errors();
        }
        return $this->respond($request, $response, $body, $exception);
    }

    private function internalError(ServerRequestInterface $request, Throwable $exception): ResponseInterface
    {
        $this->log('Uncaught', $exception);
        $response = $this->responseFactory->createResponse(500);
        $body = $this->problem($response, 500);
        if ($this->debug) {
            $body['exception'] = [
                'class' => $exception::class,
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'trace' => explode("\n", $exception->getTraceAsString()),
            ];
        }
        return $this->respond($request, $response, $body, $exception, $this->debug ? $this->debugErrorPage : null);
    }

    private function log(string $prefix, Throwable $exception): void
    {
        try {
            $this->logger->error(
                sprintf('%s %s: %s', $prefix, $exception::class, $exception->getMessage()),
                ['exception' => $exception],
            );
        } catch (Throwable) {
            // A broken logger must not change the response.
        }
    }

    /**
     * The only place that chooses the format of an error.
     *
     * @param array<string, mixed> $problem
     * @param DebugErrorPage|null $debugPage only for the errors it can draw
     */
    private function respond(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $problem,
        Throwable $exception,
        ?DebugErrorPage $debugPage = null,
    ): ResponseInterface {
        if ($this->htmlErrorRenderer === null && $debugPage === null) {
            return $this->json($response, $problem);
        }
        $response = $response->withAddedHeader('Vary', 'Accept');
        if (!AcceptHeader::prefersHtml($request->getHeaderLine('Accept'))) {
            return $this->json($response, $problem);
        }
        if ($debugPage !== null) {
            try {
                // A Content-Type of the response does not win over the one of the page.
                return $this->html($debugPage->render(
                    $request,
                    $response->withoutHeader('Content-Type'),
                    $exception,
                ));
            } catch (Throwable $failure) {
                $this->log('Debug error page failed:', $failure);
                $response = $this->withEmptyBody($response);
            }
        }
        if ($this->htmlErrorRenderer === null) {
            return $this->json($response, $problem);
        }
        try {
            // A Content-Type of the HTTP exception does not win here either.
            return $this->html($this->htmlErrorRenderer->render(
                $request,
                $response->withoutHeader('Content-Type'),
                $problem,
                $exception,
            ));
        } catch (Throwable $failure) {
            $this->log('HTML error page failed:', $failure);
            return $this->json($this->withEmptyBody($response), $problem);
        }
    }

    private function html(ResponseInterface $page): ResponseInterface
    {
        return $page->hasHeader('Content-Type') ? $page : $page->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * The body is a stream that every copy of a PSR-7 response shares, so after a page that may have been half written
     * the next format needs a new response.
     */
    private function withEmptyBody(ResponseInterface $response): ResponseInterface
    {
        $empty = $this->responseFactory->createResponse($response->getStatusCode(), $response->getReasonPhrase());
        foreach ($response->getHeaders() as $name => $values) {
            $empty = $empty->withHeader((string) $name, $values);
        }
        return $empty;
    }

    /** @return array<string, mixed> */
    private function problem(ResponseInterface $response, int $status): array
    {
        $title = $response->getReasonPhrase();
        $body = ['type' => 'about:blank'];
        if ($title !== '') {
            $body['title'] = $title;
        }
        $body['status'] = $status;
        return $body;
    }

    /** @param array<string, mixed> $body */
    private function json(ResponseInterface $response, array $body): ResponseInterface
    {
        if (isset($body['errors'])) {
            $body['errors'] = (object) $body['errors'];
        }
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $response->getBody()->write($json !== false ? $json : self::GENERIC_BODY);
        return $response->withHeader('content-type', 'application/problem+json');
    }
}
