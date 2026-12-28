<?php

namespace Touch\Core\Factories;

use GuzzleHttp\Psr7\ServerRequest as GuzzleServerRequest;
use League\Route\Http\Exception\BadRequestException;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Touch\Http\Request;
use Touch\Http\TrustedProxies;

/**
 * Builds the request of the current call from PHP's globals, with what the trusted proxies of the config say.
 *
 * @internal
 */
final class ServerRequest
{
    private const array FORM_TYPES = ['application/x-www-form-urlencoded', 'multipart/form-data'];

    public static function create(?ContainerInterface $container = null): Request
    {
        $request = self::fromGlobals();
        /** @var '*'|list<string> $proxies */
        $proxies = $container?->get('config')->get('trusted_proxies', []) ?? [];
        if ($proxies === []) {
            return $request;
        }
        $remoteAddr = $request->getServerParams()['REMOTE_ADDR'] ?? '';

        return (new TrustedProxies($proxies))->apply($request, is_string($remoteAddr) ? $remoteAddr : '');
    }

    private static function fromGlobals(): Request
    {
        try {
            $request = self::fromGlobalsWithoutFiles();
        } catch (\InvalidArgumentException) {
            return self::rejected();
        }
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
     * Guzzle does not accept some headers that PHP lets through, such as a value with a control character. The request
     * is created on boot, outside the router, so instead of throwing this gives a request without body and with no
     * header but `Accept`, which the router answers with a 400. Guzzle's message is dropped: it has the value of the
     * header, maybe a credential.
     */
    private static function rejected(): Request
    {
        try {
            $uri = Request::getUriFromGlobals();
        } catch (\InvalidArgumentException) {
            $uri = '/';
        }
        $request = new Request($_SERVER['REQUEST_METHOD'] ?? 'GET', $uri, serverParams: $_SERVER);

        try {
            // It chooses the format of the 400: HTML or problem+json.
            if (isset($_SERVER['HTTP_ACCEPT'])) {
                $request = $request->withHeader('Accept', $_SERVER['HTTP_ACCEPT']);
            }
        } catch (\InvalidArgumentException) {
            // It is the header that is not valid.
        }

        return $request->withAttribute(
            Request::REJECTION,
            new BadRequestException('The request has a header or a URL that is not valid'),
        );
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
