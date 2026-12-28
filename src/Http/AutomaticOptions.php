<?php

namespace Touch\Http;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The handler of the automatic OPTIONS answer. It has a class of its own so TouchStrategy can tell it apart from the
 * routes of the application, which go through the ArgumentResolver.
 *
 * @internal
 */
final class AutomaticOptions
{
    /** @param Closure(ServerRequestInterface, array<string, string>): ResponseInterface $answer */
    public function __construct(private readonly Closure $answer) {}

    /** @param array<string, string> $args */
    public function __invoke(ServerRequestInterface $request, array $args): ResponseInterface
    {
        return ($this->answer)($request, $args);
    }
}
