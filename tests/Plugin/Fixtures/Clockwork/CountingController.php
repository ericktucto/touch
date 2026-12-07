<?php

namespace Touch\Tests\Plugin\Fixtures\Clockwork;

use Psr\Http\Message\ResponseInterface;
use Touch\Http\Response;

class CountingController
{
    public static int $built = 0;

    public function __construct()
    {
        self::$built++;
    }

    public function show(): ResponseInterface
    {
        return Response::json(['shown' => true]);
    }
}
