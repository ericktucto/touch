<?php

namespace Touch\Tests\Integration\Fixtures\Controllers;

use LogicException;

/** Throws when it is created, for tests of what must not create a controller. */
class UncreatableController
{
    public function __construct()
    {
        throw new LogicException('The controller was created');
    }

    public function show(): array
    {
        return [];
    }

    public function __invoke(): array
    {
        return [];
    }
}
