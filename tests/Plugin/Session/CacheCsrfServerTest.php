<?php

namespace Touch\Tests\Plugin\Session;

/** The tests of CsrfServerTest with the sessions in a cache. */
final class CacheCsrfServerTest extends CsrfServerTest
{
    protected const array OPTIONS = ['persistence' => ['cache' => ['pool' => 'sessions']]];

    public static function lockingModes(): array
    {
        return ['cache' => [[], '/protected-sign-in']];
    }
}
