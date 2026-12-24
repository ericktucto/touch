<?php

namespace Touch\Plugin\Session;

/**
 * The CSRF token of the request being handled, for what lives as long as the application, such as the Twig functions.
 *
 * @internal
 */
final class CsrfTokenHolder
{
    private ?CsrfToken $token = null;

    /** Sets the token of the request, and returns the one it replaces. */
    public function swap(?CsrfToken $token): ?CsrfToken
    {
        $previous = $this->token;
        $this->token = $token;

        return $previous;
    }

    /** The token of the request being handled, or null outside one. */
    public function token(): ?CsrfToken
    {
        return $this->token;
    }
}
