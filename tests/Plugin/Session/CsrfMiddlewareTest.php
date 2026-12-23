<?php

namespace Touch\Tests\Plugin\Session;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use League\Route\Http\Exception\ForbiddenException;
use LogicException;
use Mezzio\Session\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Touch\Plugin\Session\CsrfMiddleware;
use Touch\Plugin\Session\CsrfToken;

class CsrfMiddlewareTest extends TestCase
{
    #[Test]
    public function needs_the_sessions_plugin(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('register Touch\Plugin\Session\SessionProvider');

        (new CsrfMiddleware())->process(
            new ServerRequest('POST', '/'),
            $this->createStub(RequestHandlerInterface::class),
        );
    }

    private function statusOf(ServerRequest $request): int
    {
        $token = new CsrfToken(new Session(['_csrf_token' => 'good']));
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(new Response(200));

        try {
            return (new CsrfMiddleware())
                ->process($request->withAttribute(CsrfToken::class, $token), $handler)
                ->getStatusCode();
        } catch (ForbiddenException $exception) {
            return $exception->getStatusCode();
        }
    }

    /** @return array<string, array{array<string, string|list<string>>, array<string, mixed>, int}> */
    public static function sentTokens(): array
    {
        return [
            'field' => [[], ['_token' => 'good'], 200],
            'field as array' => [[], ['_token' => ['good']], 403],
            'header sent twice' => [['X-CSRF-Token' => ['good', 'good']], [], 403],
            'empty header, good field' => [['X-CSRF-Token' => ''], ['_token' => 'good'], 200],
            'good header, bad field' => [['X-CSRF-Token' => 'good'], ['_token' => 'bad'], 200],
            'bad header, good field' => [['X-CSRF-Token' => 'bad'], ['_token' => 'good'], 403],
        ];
    }

    #[Test]
    #[DataProvider('sentTokens')]
    public function reads_the_token_of_the_header_or_of_the_field(array $headers, array $body, int $status): void
    {
        $request = (new ServerRequest('POST', '/', $headers))->withParsedBody($body);

        $this->assertSame($status, $this->statusOf($request));
    }

    #[Test]
    public function a_method_in_lowercase_is_checked(): void
    {
        $this->assertSame(403, $this->statusOf(new ServerRequest('post', '/')));
    }

    /** @return array<string, array{string}> */
    public static function safeMethods(): array
    {
        return ['GET' => ['GET'], 'HEAD' => ['HEAD'], 'OPTIONS' => ['OPTIONS'], 'TRACE' => ['TRACE']];
    }

    #[Test]
    #[DataProvider('safeMethods')]
    public function a_safe_method_needs_no_token(string $method): void
    {
        $this->assertSame(200, $this->statusOf(new ServerRequest($method, '/')));
    }
}
