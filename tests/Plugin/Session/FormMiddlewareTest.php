<?php

namespace Touch\Tests\Plugin\Session;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use LogicException;
use Mezzio\Flash\FlashMessages;
use Mezzio\Flash\FlashMessagesInterface;
use Mezzio\Session\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Touch\Http\ValidationException;
use Touch\Plugin\Session\FormMiddleware;
use Touch\Plugin\Session\PreviousForm;

class FormMiddlewareTest extends TestCase
{
    private const array ERRORS = ['email' => ['Email is not a valid email address']];

    private Session $session;

    protected function setUp(): void
    {
        $this->session = new Session([]);
    }

    /** @param array<string, mixed> $body */
    private function form(
        string $method = 'POST',
        string $accept = 'text/html',
        string $uri = 'http://example.com/users?tab=2',
        array $body = [],
    ): ServerRequestInterface {
        $headers = $accept === '' ? [] : ['Accept' => $accept];

        return (new ServerRequest($method, $uri, $headers))
            ->withParsedBody($body)
            ->withAttribute(PreviousForm::class, new PreviousForm(FlashMessages::createFromSession($this->session)));
    }

    private function invalid(): RequestHandlerInterface
    {
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new ValidationException(self::ERRORS));

        return $handler;
    }

    private function send(ServerRequestInterface $request, ?FormMiddleware $middleware = null): ResponseInterface
    {
        return ($middleware ?? new FormMiddleware())->process($request, $this->invalid());
    }

    /** What the next request finds. */
    private function next(): PreviousForm
    {
        return new PreviousForm(FlashMessages::createFromSession($this->session));
    }

    #[Test]
    public function redirects_a_form_to_itself_and_keeps_the_errors_and_values(): void
    {
        $body = ['name' => 'Erick', 'email' => 'bad', 'tags' => ['a', 'b'], 'password' => 'secret'];

        $response = $this->send($this->form(body: $body));

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/users?tab=2', $response->getHeaderLine('Location'));
        $next = $this->next();
        $this->assertSame(self::ERRORS, $next->errors());
        $this->assertSame('Erick', $next->old('name'));
        $this->assertSame('bad', $next->old('email'));
        $this->assertSame(['a', 'b'], $next->old('tags'));
        $this->assertNull($next->old('password'));
    }

    /** @return array<string, array{string}> */
    public static function notHtml(): array
    {
        return ['JSON' => ['application/json'], 'wildcard' => ['*/*'], 'no header' => ['']];
    }

    #[Test]
    #[DataProvider('notHtml')]
    public function a_client_that_does_not_ask_for_html_gets_the_exception(string $accept): void
    {
        $this->expectException(ValidationException::class);

        $this->send($this->form(accept: $accept));
    }

    /** @return array<string, array{string}> */
    public static function safeMethods(): array
    {
        return ['GET' => ['GET'], 'HEAD' => ['HEAD'], 'OPTIONS' => ['OPTIONS'], 'TRACE' => ['TRACE']];
    }

    #[Test]
    #[DataProvider('safeMethods')]
    public function a_safe_method_gets_the_exception(string $method): void
    {
        $this->expectException(ValidationException::class);

        $this->send($this->form($method));
    }

    #[Test]
    public function another_exception_goes_on(): void
    {
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new RuntimeException('boom'));

        $this->expectExceptionObject(new RuntimeException('boom'));

        (new FormMiddleware())->process($this->form(), $handler);
    }

    #[Test]
    public function a_response_goes_on_and_the_flash_is_not_touched(): void
    {
        $flash = $this->createMock(FlashMessagesInterface::class);
        $flash->expects($this->never())->method($this->anything());
        $request = $this->form(body: ['name' => 'x'])
            ->withAttribute(PreviousForm::class, new PreviousForm($flash));
        $response = new Response(201);
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);

        $this->assertSame($response, (new FormMiddleware())->process($request, $handler));
    }

    #[Test]
    public function sensitive_fields_are_not_saved_at_any_level(): void
    {
        $body = [
            '_token' => 't',
            'Password' => 'a',
            'password' => 'b',
            'password_confirmation' => 'c',
            'card' => '4111',
            'user' => ['current_password' => 'd', 'card' => '4111', '_token' => 't', 'name' => 'Erick'],
        ];

        $this->send($this->form(body: $body), new FormMiddleware(except: ['card']));

        $next = $this->next();
        foreach (['_token', 'Password', 'password', 'password_confirmation', 'card'] as $field) {
            $this->assertNull($next->old($field), $field);
        }
        $this->assertSame(['name' => 'Erick'], $next->old('user'));
    }

    #[Test]
    public function invalid_utf8_does_not_lose_the_form(): void
    {
        $this->send($this->form(body: ['name' => "Jos\xE9"]));

        $next = $this->next();
        $this->assertSame(self::ERRORS, $next->errors());
        $this->assertSame("Jos\u{FFFD}", $next->old('name'));
    }

    #[Test]
    public function goes_back_to_the_given_path(): void
    {
        $response = $this->send($this->form(), new FormMiddleware('/users/create?step=1'));

        $this->assertSame('/users/create?step=1', $response->getHeaderLine('Location'));
    }

    /** @return array<string, array{string}> */
    public static function notLocal(): array
    {
        return [
            'absolute' => ['https://evil.com'],
            'scheme relative' => ['//evil.com'],
            'backslash' => ['/\evil.com'],
            'relative' => ['users'],
            'empty' => [''],
            'line break' => ["/users\r\nX-Evil: 1"],
            'trailing line break' => ["/users\n"],
            'tab' => ["/\t/evil.com"],
        ];
    }

    #[Test]
    #[DataProvider('notLocal')]
    public function the_given_path_must_be_local(string $to): void
    {
        $this->expectException(InvalidArgumentException::class);

        new FormMiddleware($to);
    }

    /** @return array<string, array{string, string}> */
    public static function paths(): array
    {
        return [
            'two slashes' => ['http://example.com//evil.com/x', '/evil.com/x'],
            'three slashes' => ['http://example.com///evil.com/x', '/evil.com/x'],
            'backslash' => ['http://example.com/\evil.com', '/%5Cevil.com'],
            'no path' => ['http://example.com', '/'],
        ];
    }

    #[Test]
    #[DataProvider('paths')]
    public function never_redirects_to_another_host(string $uri, string $location): void
    {
        $response = $this->send($this->form(uri: $uri));

        $this->assertSame($location, $response->getHeaderLine('Location'));
    }

    #[Test]
    public function needs_the_sessions_plugin_before_running_the_route(): void
    {
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->never())->method('handle');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('register Touch\Plugin\Session\SessionProvider');

        (new FormMiddleware())->process(new ServerRequest('POST', '/'), $handler);
    }
}
