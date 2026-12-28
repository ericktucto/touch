<?php

namespace Touch\Http;

use DateTimeImmutable;
use Override;
use Psr\Clock\ClockInterface;

/**
 * The time of the system, for when no other clock is given.
 *
 * @internal
 */
final class SystemClock implements ClockInterface
{
    #[Override]
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }
}
