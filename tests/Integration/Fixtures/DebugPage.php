<?php

namespace Touch\Tests\Integration\Fixtures;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;
use Touch\Http\DebugErrorPage;

/** Records what it receives and writes a minimal page; it can leave out Content-Type or fail half way. */
class DebugPage implements DebugErrorPage
{
    /** @var list<array{response: ResponseInterface, exception: Throwable}> */
    public array $calls = [];

    public function __construct(
        private readonly ?string $contentType = null,
        private readonly bool $fails = false,
    ) {}

    #[\Override]
    public function render(
        ServerRequestInterface $request,
        ResponseInterface $response,
        Throwable $exception,
    ): ResponseInterface {
        $this->calls[] = ['response' => $response, 'exception' => $exception];
        $response->getBody()->write('<h1>trace</h1>');
        if ($this->fails) {
            throw new RuntimeException('debug page broken');
        }
        return $this->contentType === null ? $response : $response->withHeader('Content-Type', $this->contentType);
    }
}
