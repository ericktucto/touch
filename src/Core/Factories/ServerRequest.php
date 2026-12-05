<?php

namespace Touch\Core\Factories;

use Touch\Http\Request;

class ServerRequest
{
    public static function create()
    {
        $request = Request::fromGlobals();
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
            ->withParsedBody($request->getParsedBody())
            ->withUploadedFiles($request->getUploadedFiles());
    }
}
