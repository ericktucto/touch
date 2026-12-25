<?php

namespace Touch\Plugin\Session;

use Mezzio\Session\SessionInterface;

/**
 * The CSRF token of the session, an attribute of each request (`CsrfToken::class`). There is one per session and using
 * it does not consume it, so two forms or two tabs share it. A regenerated session (login, logout) gets a new one. The
 * session is not opened until a method needs it.
 *
 * @api
 */
final class CsrfToken
{
    private const string SESSION_KEY = SessionKeys::CSRF_TOKEN;

    private bool $generated = false;

    /**
     * @internal The sessions plugin makes one for each request.
     */
    public function __construct(private readonly SessionInterface $session) {}

    /** The token, created if the session does not have one yet. */
    public function value(): string
    {
        $token = $this->stored();
        // The token from before a login must not be valid after it, also on a page drawn by the login request.
        if ($token === null || ($this->session->isRegenerated() && !$this->generated)) {
            $token = bin2hex(random_bytes(32));
            $this->session->set(self::SESSION_KEY, $token);
            $this->generated = true;
        }
        return $token;
    }

    /** The hidden input for an HTML form. */
    public function field(): string
    {
        $value = htmlspecialchars($this->value(), ENT_QUOTES | ENT_SUBSTITUTE);

        return "<input type=\"hidden\" name=\"_token\" value=\"{$value}\">";
    }

    /** Whether `$token` is the one of the session. It never creates one. */
    public function isValid(string $token): bool
    {
        if ($token === '') {
            return false;
        }
        $stored = $this->stored();

        return $stored !== null && hash_equals($stored, $token);
    }

    /**
     * Removes the token of a regenerated session, unless this request made it. Mezzio has no hook for regenerate(),
     * so it is called after the route. It does not open a session that the route did not use.
     *
     * @internal
     */
    public function forgetIfRegenerated(): void
    {
        if ($this->session->isRegenerated() && !$this->generated) {
            $this->session->unset(self::SESSION_KEY);
        }
    }

    private function stored(): ?string
    {
        $token = $this->session->get(self::SESSION_KEY);

        return is_string($token) && $token !== '' ? $token : null;
    }
}
