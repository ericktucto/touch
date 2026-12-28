<?php

namespace Touch\Tests\Integration\Fixtures\Arguments;

class InvokableGreeting
{
    public function __invoke(string $name): array
    {
        return ['hello' => $name];
    }
}
