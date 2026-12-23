<?php

namespace Touch\Tests\Integration\Fixtures;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;
use Touch\Http\HtmlErrorRenderer;

/** Records what it receives and writes a minimal page; it can leave out Content-Type or fail half way. */
class ErrorPages implements HtmlErrorRenderer
{
    /** @var list<array{response: ResponseInterface, problem: array<string, mixed>, exception: Throwable}> */
    public array $calls = [];

    public function __construct(
        private readonly ?string $contentType = 'text/html; charset=utf-8',
        private readonly bool $fails = false,
    ) {}

    #[\Override]
    public function render(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $problem,
        Throwable $exception,
    ): ResponseInterface {
        $this->calls[] = ['response' => $response, 'problem' => $problem, 'exception' => $exception];
        $response->getBody()->write("<h1>{$problem['status']}</h1>");
        if ($this->fails) {
            throw new RuntimeException('template broken');
        }
        return $this->contentType === null ? $response : $response->withHeader('Content-Type', $this->contentType);
    }
}
