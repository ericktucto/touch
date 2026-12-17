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
 * @internal
 */
final class ThrowableHandler implements MiddlewareInterface
{
    private const string GENERIC_BODY = '{"type":"about:blank","title":"Internal Server Error","status":500}';

    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly bool $debug,
        private readonly LoggerInterface $logger,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (HttpException $exception) {
            return $this->httpError($exception);
        } catch (Throwable $exception) {
            return $this->internalError($exception);
        }
    }

    /**
     * The status line carries the standard phrase, never the exception message (it may hold anything and is not
     * encoded for headers). Encoded safely: invalid UTF-8 in the message makes a plain json_encode() return false.
     */
    private function httpError(HttpException $exception): ResponseInterface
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
            $body['errors'] = (object) $exception->errors();
        }
        return $this->json($response, $body);
    }

    private function internalError(Throwable $exception): ResponseInterface
    {
        try {
            $this->logger->error(
                sprintf('Uncaught %s: %s', $exception::class, $exception->getMessage()),
                ['exception' => $exception],
            );
        } catch (Throwable) {
            // A broken logger must not change the response.
        }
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
        return $this->json($response, $body);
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
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $response->getBody()->write($json !== false ? $json : self::GENERIC_BODY);
        return $response->withHeader('content-type', 'application/problem+json');
    }
}
