<?php

namespace Touch\Tests\Plugin\Session;

use Mezzio\Session\LazySession;
use Mezzio\Session\Session;
use Mezzio\Session\SessionPersistenceInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Touch\Plugin\Session\CsrfToken;

class CsrfTokenTest extends TestCase
{
    #[Test]
    public function generates_one_token_and_keeps_it(): void
    {
        $session = new Session([]);
        $token = new CsrfToken($session);

        $value = $token->value();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $value);
        $this->assertSame($value, $token->value());
        $this->assertSame($value, (new CsrfToken($session))->value());
    }

    #[Test]
    public function is_valid_only_with_the_token_of_the_session(): void
    {
        $token = new CsrfToken(new Session(['_csrf_token' => 'abc']));

        $this->assertTrue($token->isValid('abc'));
        $this->assertFalse($token->isValid('abd'));
        $this->assertFalse($token->isValid(''));
    }

    #[Test]
    public function is_valid_never_creates_a_token(): void
    {
        $session = new Session([]);

        $this->assertFalse((new CsrfToken($session))->isValid('abc'));
        $this->assertSame([], $session->toArray());
    }

    #[Test]
    public function the_field_escapes_the_value(): void
    {
        $token = new CsrfToken(new Session(['_csrf_token' => '"><b>']));

        $this->assertSame('<input type="hidden" name="_token" value="&quot;&gt;&lt;b&gt;">', $token->field());
    }

    #[Test]
    public function a_regenerated_session_gets_a_new_token_when_asked(): void
    {
        $token = new CsrfToken((new Session(['_csrf_token' => 'old']))->regenerate());

        $value = $token->value();
        $token->forgetIfRegenerated();

        $this->assertNotSame('old', $value);
        $this->assertSame($value, $token->value());
    }

    #[Test]
    public function a_regenerated_session_forgets_the_token_at_the_end(): void
    {
        $session = (new Session(['_csrf_token' => 'old']))->regenerate();

        (new CsrfToken($session))->forgetIfRegenerated();

        $this->assertSame([], $session->toArray());
    }

    #[Test]
    public function a_session_that_was_not_regenerated_keeps_its_token(): void
    {
        $session = new Session(['_csrf_token' => 'old']);

        (new CsrfToken($session))->forgetIfRegenerated();

        $this->assertSame(['_csrf_token' => 'old'], $session->toArray());
    }

    #[Test]
    public function forgetting_does_not_open_an_unused_session(): void
    {
        $persistence = $this->createMock(SessionPersistenceInterface::class);
        $persistence->expects($this->never())->method('initializeSessionFromRequest');
        $session = new LazySession($persistence, new \GuzzleHttp\Psr7\ServerRequest('GET', '/'));

        (new CsrfToken($session))->forgetIfRegenerated();
    }
}
