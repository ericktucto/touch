<?php

namespace Touch\Http;

use GuzzleHttp\Psr7\Response as GuzzleResponse;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Shortcuts to build HTML, JSON, redirect, `201`, `204` and download responses.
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

    /**
     * `201 Created` with the `Location` of the new resource, and its data as JSON. With `null` there is no body.
     *
     * @throws \JsonException if the data cannot be encoded as JSON
     * @throws InvalidArgumentException if the location has control characters
     */
    public static function created(array|object|null $data, string $location): GuzzleResponse
    {
        $response = $data === null ? new GuzzleResponse(201) : self::json($data, 201);

        return $response->withHeader('Location', $location);
    }

    /** `204 No Content`: no body and no `Content-Type`. */
    public static function noContent(): GuzzleResponse
    {
        return new GuzzleResponse(204);
    }

    /**
     * A file the client saves (`Content-Disposition: attachment`), from a path or a PSR-7 stream, without loading it
     * into memory. A path is opened here, and its base name is the default name.
     *
     * Check that a path that comes from the request stays in the directory you expect (path traversal). The content
     * type is never guessed: a browser could run as HTML what a user uploaded.
     *
     * @throws InvalidArgumentException if there is no name (required with a stream), or the content type has control
     *         characters
     * @throws RuntimeException if the path is not a file that can be read
     */
    public static function download(
        StreamInterface|string $file,
        ?string $name = null,
        string $contentType = 'application/octet-stream',
    ): GuzzleResponse {
        if (is_string($file)) {
            // Not basename(): it depends on the locale, and can cut a name that is not ASCII.
            $path = str_replace(DIRECTORY_SEPARATOR, '/', $file);
            $name ??= substr($path, (int) strrpos("/{$path}", '/'));
            $file = self::open($file);
        }
        if ($name === null || $name === '') {
            throw new InvalidArgumentException('A download needs a file name, and a stream has none');
        }

        $response = new GuzzleResponse(200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => self::attachment($name),
            'X-Content-Type-Options' => 'nosniff',
        ], $file);
        // The size of a stream that cannot be rewound is not what is left to send (a pipe reports 0).
        $size = $file->isSeekable() ? $file->getSize() : null;

        return $size === null ? $response : $response->withHeader('Content-Length', (string) $size);
    }

    private static function open(string $path): StreamInterface
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException("Cannot download '{$path}': it is not a file that can be read");
        }

        return Utils::streamFor(Utils::tryFopen($path, 'rb'));
    }

    /**
     * The `Content-Disposition` of RFC 6266: `filename` in ASCII and, for a name that is not, `filename*` in UTF-8.
     * Control characters and path separators become `_`, and so does in `filename` what would break its quotes.
     */
    private static function attachment(string $name): string
    {
        // A name that is not UTF-8 is read byte by byte, and gets no `filename*`.
        $utf8 = preg_match('//u', $name) === 1;
        $flag = $utf8 ? 'u' : '';
        $unsafe = $utf8 ? '\x00-\x1F\x7F-\x{9F}' : '\x00-\x1F\x7F';
        $clean = (string) preg_replace("#[{$unsafe}/\\\\]#{$flag}", '_', $name);
        $ascii = (string) preg_replace('/[^\x20-\x7E]|"/' . $flag, '_', $clean);
        $disposition = "attachment; filename=\"{$ascii}\"";

        if ($utf8 && preg_match('/[^\x00-\x7F]/', $clean) === 1) {
            $disposition .= "; filename*=UTF-8''" . rawurlencode($clean);
        }

        return $disposition;
    }
}
