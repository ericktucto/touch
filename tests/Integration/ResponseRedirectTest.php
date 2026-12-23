<?php

namespace Touch\Tests\Integration;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Touch\Http\Response;

class ResponseRedirectTest extends TestCase
{
    #[Test]
    public function redirects_with_302_and_an_empty_body_by_default(): void
    {
        $response = Response::redirect('/login');

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaderLine('Location'));
        $this->assertSame('', (string) $response->getBody());
    }

    /** @return array<string, array{int}> */
    public static function redirectStatuses(): array
    {
        return ['301' => [301], '302' => [302], '303' => [303], '307' => [307], '308' => [308]];
    }

    #[Test]
    #[DataProvider('redirectStatuses')]
    public function accepts_the_redirect_statuses(int $status): void
    {
        $this->assertSame($status, Response::redirect('/', $status)->getStatusCode());
    }

    /** @return array<string, array{int}> */
    public static function otherStatuses(): array
    {
        return ['200' => [200], '201' => [201], '300' => [300], '304' => [304], '400' => [400]];
    }

    #[Test]
    #[DataProvider('otherStatuses')]
    public function rejects_other_statuses(int $status): void
    {
        $this->expectException(InvalidArgumentException::class);

        Response::redirect('/', $status);
    }

    #[Test]
    public function rejects_a_url_with_control_characters(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Response::redirect("/home\r\nSet-Cookie: stolen=1");
    }
}
