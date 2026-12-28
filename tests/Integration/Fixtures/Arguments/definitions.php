<?php

use Touch\Http\ArgumentResolver;
use Touch\Tests\Integration\Fixtures\Arguments\GreetingResolver;

use function DI\autowire;

return [
    ArgumentResolver::class => autowire(GreetingResolver::class),
];
