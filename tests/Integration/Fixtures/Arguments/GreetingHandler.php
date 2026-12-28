<?php

namespace Touch\Tests\Integration\Fixtures\Arguments;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Touch\Http\Response;

class GreetingHandler implements RequestHandlerInterface
{
    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return Response::json(['hello' => $request->getAttribute('name')]);
    }
}
