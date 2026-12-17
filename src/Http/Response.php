<?php

namespace Touch\Http;

use GuzzleHttp\Psr7\Response as GuzzleResponse;

/**
 * Shortcuts to build HTML and JSON responses.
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
}
