<?php

namespace Touch\Tests\Integration\Fixtures;

use Psr\Log\AbstractLogger;
use Stringable;

class ArrayLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array}> */
    public array $records = [];

    public function __construct(private readonly bool $throws = false) {}

    #[\Override]
    public function log($level, string|Stringable $message, array $context = []): void
    {
        if ($this->throws) {
            throw new \LogicException('logger down');
        }
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }
}
