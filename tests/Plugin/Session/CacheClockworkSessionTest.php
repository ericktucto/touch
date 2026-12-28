<?php

namespace Touch\Tests\Plugin\Session;

/** The tests of ClockworkSessionTest with the sessions in a cache. */
final class CacheClockworkSessionTest extends ClockworkSessionTest
{
    protected const array OPTIONS = ['persistence' => ['cache' => ['pool' => 'sessions']]];

    protected const string NON_LOCKING = 'yes';
}
