<?php

namespace Touch\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Sends a PSR-7 response with PHP's header() and echo. The body goes out in chunks, so a large file is never loaded
 * whole into memory.
 *
 * @internal
 */
final class ResponseEmitter
{
    private const int CHUNK_SIZE = 8192;

    /**
     * @param bool $sendBody False for a HEAD request: the headers are the ones of GET and the body is not read
     */
    public function emit(ResponseInterface $response, bool $sendBody = true): void
    {
        $status = $response->getStatusCode();
        $hasBody = $status >= 200 && $status !== 204 && $status !== 304;

        if (headers_sent($file, $line)) {
            error_log(
                "Touch: the status and headers of the response could not be sent, output started in {$file}:{$line}",
            );
        } else {
            $this->sendHead($response, $hasBody);
        }

        if ($hasBody && $sendBody) {
            $this->sendBody($response->getBody());
        }
    }

    private function sendHead(ResponseInterface $response, bool $hasBody): void
    {
        $body = $response->getBody();
        // The size of a body that cannot be rewound is not what is left to send (a pipe reports 0).
        $size = $body->isSeekable() ? $body->getSize() : null;
        if ($this->outputMayChange()) {
            // The length would cut the body short: whatever is in a buffer is sent before it, or a handler rewrites it.
            $response = $response->withoutHeader('Content-Length');
        } elseif ($hasBody && $size !== null && !$response->hasHeader('Content-Length')) {
            $response = $response->withHeader('Content-Length', (string) $size);
        }

        foreach ($response->getHeaders() as $name => $values) {
            $name = ucwords((string) $name, '-');
            // Set-Cookie is always added, or it would erase the cookies of setcookie() and session_start().
            $replace = strcasecmp($name, 'Set-Cookie') !== 0;
            foreach ($values as $value) {
                header("{$name}: {$value}", $replace);
                $replace = false;
            }
        }

        // PHP adds its default Content-Type to a response without one, and these have no body to describe. Setting one
        // and removing it is how to turn that off.
        $empty = $response->getStatusCode() === 204 || ($response->getStatusCode() === 201 && $size === 0);
        if ($empty && !$response->hasHeader('Content-Type')) {
            header('Content-Type: text/plain');
            header_remove('Content-Type');
        }

        // After the headers: PHP changes the code to 302 if a Location comes after a status that is not 3xx or 201.
        $version = $response->getProtocolVersion();
        $line = rtrim("HTTP/{$version} {$response->getStatusCode()} {$response->getReasonPhrase()}");
        header($line, true, $response->getStatusCode());
    }

    /** True if a buffer holds output that goes out before the body, or has a handler that can rewrite it. */
    private function outputMayChange(): bool
    {
        foreach (ob_get_status(true) as $buffer) {
            if ($buffer['buffer_used'] > 0 || $buffer['name'] !== 'default output handler') {
                return true;
            }
        }
        return false;
    }

    private function sendBody(StreamInterface $body): void
    {
        if ($body->isSeekable()) {
            $body->rewind();
        }
        while (!$body->eof()) {
            echo $body->read(self::CHUNK_SIZE);
        }
    }
}
