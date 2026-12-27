<?php

namespace Touch\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Draws an exception as a page for the developer, with the trace and the code. Touch uses it when the container has
 * one, only with debug, on a 500 (not on the HTTP exceptions) and for a client that prefers HTML, before
 * HtmlErrorRenderer. If it throws, Touch logs the failure and answers as if there were none.
 *
 * Unlike HtmlErrorRenderer it receives no problem+json members: it shows the exception itself.
 *
 * @internal
 */
interface DebugErrorPage
{
    /**
     * @param ResponseInterface $response the error response with its status and headers, and an empty body
     * @return ResponseInterface $response with the page as its body; without a Content-Type, Touch sets the HTML one
     */
    public function render(
        ServerRequestInterface $request,
        ResponseInterface $response,
        Throwable $exception,
    ): ResponseInterface;
}
