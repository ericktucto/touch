<?php

namespace Touch\Http;

use League\Route\Http\Exception as HttpException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Turns uncaught exceptions into JSON responses. HTTP exceptions keep their status and message; anything else
 * becomes a generic 500 so internal details never leak, unless debug is enabled.
 */
class ThrowableHandler implements MiddlewareInterface
{
    private const string GENERIC_BODY = '{"status_code":500,"reason_phrase":"Internal Server Error"}';

    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly bool $debug,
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
     * Same response as HttpException::buildJsonResponse() (status, the exception's headers such as Allow, and its
     * message), but encoded safely: league/route encodes without flags, and invalid UTF-8 in the message makes
     * json_encode() return false and the body write throw a TypeError.
     */
    private function httpError(HttpException $exception): ResponseInterface
    {
        $status = $exception->getStatusCode();
        $response = $this->responseFactory->createResponse($status, $exception->getMessage());
        foreach ($exception->getHeaders() as $name => $value) {
            $response = $response->withAddedHeader($name, $value);
        }
        return $this->json($response, ['status_code' => $status, 'reason_phrase' => $exception->getMessage()]);
    }

    private function internalError(Throwable $exception): ResponseInterface
    {
        $reason = 'Internal Server Error';
        $body = ['status_code' => 500, 'reason_phrase' => $reason];
        if ($this->debug) {
            $body['exception'] = [
                'class' => $exception::class,
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'trace' => explode("\n", $exception->getTraceAsString()),
            ];
        }
        return $this->json($this->responseFactory->createResponse(500, $reason), $body);
    }

    private function json(ResponseInterface $response, array $body): ResponseInterface
    {
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $response->getBody()->write($json !== false ? $json : self::GENERIC_BODY);
        return $response->withHeader('content-type', 'application/json');
    }
}
