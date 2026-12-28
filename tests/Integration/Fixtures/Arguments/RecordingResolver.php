<?php

namespace Touch\Tests\Integration\Fixtures\Arguments;

use Closure;
use Psr\Http\Message\ServerRequestInterface;
use Touch\Http\ArgumentResolver;

/** Keeps what it is called with, and answers with the closure given (`null` without one). */
class RecordingResolver implements ArgumentResolver
{
    /** @var list<array{handler: callable, request: ServerRequestInterface, args: array<string, string>}> */
    public array $calls = [];

    public function __construct(private readonly ?Closure $answer = null) {}

    #[\Override]
    public function resolve(callable $handler, ServerRequestInterface $request, array $args): ?array
    {
        $this->calls[] = ['handler' => $handler, 'request' => $request, 'args' => $args];

        return $this->answer === null ? null : ($this->answer)($request, $args);
    }
}
