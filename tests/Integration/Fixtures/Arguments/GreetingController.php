<?php

namespace Touch\Tests\Integration\Fixtures\Arguments;

class GreetingController
{
    public function greet(string $name): array
    {
        return ['hello' => $name];
    }
}
