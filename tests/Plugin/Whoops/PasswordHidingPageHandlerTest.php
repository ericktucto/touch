<?php

namespace Touch\Tests\Plugin\Whoops;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Touch\Plugin\Whoops\PasswordHidingPageHandler;

/** Which values of $_SERVER carry a password as a parameter, such as the ones of REDIRECT_QUERY_STRING. */
class PasswordHidingPageHandlerTest extends TestCase
{
    public static function values(): array
    {
        return [
            'query string' => ['password=x', true],
            'redirect query string, second parameter' => ['page=1&password=x', true],
            'URI' => ['/login?Passphrase=x', true],
            'Cookie header' => ['theme=dark; password=x', true],
            'encoded name' => ['%70ass=x', true],
            'plus as a space' => ['a=1&my+pass=x', true],
            'brackets' => ['user[pass]=x', true],
            'encoded brackets' => ['user%5Bpass%5D=x', true],
            'pass only in the value' => ['next=passengers', false],
            'pass in the path' => ['/passengers?page=1', false],
            'no parameter' => ['compass', false],
            'not a string' => [['password=x'], false],
        ];
    }

    #[Test]
    #[DataProvider('values')]
    public function finds_a_password_parameter(mixed $value, bool $expected): void
    {
        $method = new ReflectionMethod(PasswordHidingPageHandler::class, 'hasPasswordParameter');

        $this->assertSame($expected, $method->invoke(new PasswordHidingPageHandler(), $value));
    }
}
