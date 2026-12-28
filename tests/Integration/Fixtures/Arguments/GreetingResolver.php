<?php

namespace Touch\Tests\Integration\Fixtures\Arguments;

use Psr\Http\Message\ServerRequestInterface;
use Touch\Http\ArgumentResolver;

/** A resolver that a definitions file can name, for the compiled container. */
class GreetingResolver implements ArgumentResolver
{
    #[\Override]
    public function resolve(callable $handler, ServerRequestInterface $request, array $args): ?array
    {
        return ['name' => 'ana'];
    }
}
