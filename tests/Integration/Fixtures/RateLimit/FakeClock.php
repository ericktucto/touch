<?php

namespace Touch\Tests\Integration\Fixtures\RateLimit;

use DateTimeImmutable;
use Override;
use Psr\Clock\ClockInterface;

/** A clock that only moves when the test says so. */
final class FakeClock implements ClockInterface
{
    private float $time = 1_000_000.0;

    public function advance(float $seconds): void
    {
        $this->time += $seconds;
    }

    #[Override]
    public function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $this->time));
    }

    public function timestamp(): float
    {
        return $this->time;
    }
}
