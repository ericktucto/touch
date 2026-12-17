<?php

namespace Touch\Core\Contracts;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * A service provider that also runs code after the response has been emitted.
 *
 * @api
 */
interface TerminableProvider extends ServiceProvider
{
    /** Called after the response has been emitted. */
    public function terminate(ServerRequestInterface $request, ResponseInterface $response): void;
}
