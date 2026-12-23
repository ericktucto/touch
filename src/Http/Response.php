<?php

namespace Touch\Http;

use GuzzleHttp\Psr7\Response as GuzzleResponse;
use InvalidArgumentException;

/**
 * Shortcuts to build HTML, JSON and redirect responses.
 *
 * @api
 */
final class Response
{
    public static function html(string $html, int $status = 200): GuzzleResponse
    {
        $response = new GuzzleResponse($status, ["Content-type" => "text/html"]);
        $response->getBody()->write($html);
        $response->getBody()->rewind();
        return $response;
    }

    /**
     * @throws \JsonException if the data cannot be encoded as JSON (`NAN`, `INF`, invalid UTF-8, a resource...)
     */
    public static function json(array|object $data, int $status = 200): GuzzleResponse
    {
        return new GuzzleResponse(
            $status,
            [ "Content-Type" => "application/json; charset=utf-8", ],
            json_encode($data, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Redirects to `$url`, with an empty body. After a POST use 303, so that the browser follows with a GET. Never
     * pass a URL that comes from the request without checking it (open redirect).
     *
     * @throws InvalidArgumentException if the status is not 301, 302, 303, 307 or 308, or the URL has control
     *         characters
     */
    public static function redirect(string $url, int $status = 302): GuzzleResponse
    {
        if (!in_array($status, [301, 302, 303, 307, 308], true)) {
            throw new InvalidArgumentException("A redirect status must be 301, 302, 303, 307 or 308, got {$status}");
        }
        return new GuzzleResponse($status, ['Location' => $url]);
    }
}
