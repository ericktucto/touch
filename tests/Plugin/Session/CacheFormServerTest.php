<?php

namespace Touch\Tests\Plugin\Session;

/** The tests of FormServerTest with the sessions in a cache. */
final class CacheFormServerTest extends FormServerTest
{
    protected const array OPTIONS = ['persistence' => ['cache' => ['pool' => 'sessions']]];
}
