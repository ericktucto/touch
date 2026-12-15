<?php

namespace Touch\Core\Factories;

use GuzzleHttp\Psr7\ServerRequest as GuzzleServerRequest;
use Psr\Http\Message\ServerRequestInterface;
use Touch\Http\Request;

class ServerRequest
{
    private const array FORM_TYPES = ['application/x-www-form-urlencoded', 'multipart/form-data'];

    public static function create(): Request
    {
        $request = self::fromGlobalsWithoutFiles();
        $parsedBody = $request->getParsedBody();
        $files = $_FILES;

        // It has to run before the body is read below: once php://input is read, PHP can no longer parse it.
        if (self::hasUnparsedForm($request)) {
            [$parsedBody, $files] = self::parseForm();
        }

        $new = new Request(
            $request->getMethod(),
            $request->getUri(),
            $request->getHeaders(),
            (string) $request->getBody(),
            $request->getProtocolVersion(),
            $request->getServerParams(),
        );

        return $new
            ->withCookieParams($request->getCookieParams())
            ->withQueryParams($request->getQueryParams())
            ->withParsedBody($parsedBody)
            ->withUploadedFiles(self::normalizeFiles($files));
    }

    /**
     * Guzzle's fromGlobals() normalizes $_FILES too, but it throws on the fields normalizeFiles() below discards.
     */
    private static function fromGlobalsWithoutFiles(): ServerRequestInterface
    {
        $files = $_FILES;
        $_FILES = [];
        try {
            return Request::fromGlobals();
        } finally {
            $_FILES = $files;
        }
    }

    /**
     * PHP fills $_POST and $_FILES by itself for POST, but not for PUT, PATCH or any other method.
     */
    private static function hasUnparsedForm(ServerRequestInterface $request): bool
    {
        if ($request->getMethod() === 'POST') {
            return false;
        }

        $mediaType = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));

        return in_array($mediaType, self::FORM_TYPES, true);
    }

    /**
     * @return array{0: array<array-key, mixed>, 1: array<array-key, mixed>} same shape as [$_POST, $_FILES]
     */
    private static function parseForm(): array
    {
        try {
            return request_parse_body();
        } catch (\RequestParseBodyException) {
            // The request is created on boot, outside the router: an exception here would take the application
            // down because of a client error. PHP does the same on a malformed POST: it warns and leaves $_POST empty.
            return [[], []];
        }
    }

    /**
     * A form with files named `f[name]` and `f` makes PHP mix both shapes of $_FILES in one entry, and Guzzle throws
     * a TypeError. No real form does that, so the field is discarded: see parseForm() on why nothing can throw here.
     *
     * @param array<array-key, mixed> $files
     * @return array<array-key, mixed>
     */
    private static function normalizeFiles(array $files): array
    {
        $normalized = [];
        foreach ($files as $field => $file) {
            try {
                $normalized += GuzzleServerRequest::normalizeFiles([$field => $file]);
            } catch (\Throwable) {
                continue;
            }
        }
        return $normalized;
    }
}
