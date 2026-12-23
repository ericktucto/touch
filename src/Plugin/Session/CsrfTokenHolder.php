<?php

namespace Touch\Plugin\Session;

use LogicException;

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

    /**
     * @throws LogicException outside a request
     */
    public function token(): CsrfToken
    {
        return $this->token ?? throw new LogicException(
            'The CSRF token only exists while the application handles a request',
        );
    }
}
