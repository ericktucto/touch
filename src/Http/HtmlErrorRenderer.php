<?php

namespace Touch\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Draws the errors as HTML pages. Touch uses it when the container has one and the client prefers HTML over JSON
 * according to its `Accept` header, as a browser does; otherwise the error is answered as problem+json. With debug, a
 * plugin such as Whoops may draw the 500s with its own page instead.
 *
 * The implementation is responsible for escaping the HTML: the messages and the `exception` member hold arbitrary
 * text. `$exception` is the original exception, also without debug: use it to choose a page, but print its details
 * only from the `exception` member of `$problem`, which is there only on a 500 with debug. If it throws, Touch answers
 * problem+json instead and logs the failure.
 *
 * @api
 */
interface HtmlErrorRenderer
{
    /**
     * @param ResponseInterface $response the error response with its status and headers, and an empty body
     * @param array<string, mixed> $problem the members of the problem+json: `type`, `title` (if any), `status`,
     * `detail` (if any), `errors` (on a 422, as an array) and `exception` (only on a 500 with debug)
     * @return ResponseInterface $response with the HTML as its body
     */
    public function render(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $problem,
        Throwable $exception,
    ): ResponseInterface;
}
