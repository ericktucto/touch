<?php

namespace Touch\Plugin\Session;

/**
 * The CSRF token and the previous form of the request being handled, for what lives as long as the application, such
 * as the Twig functions.
 *
 * @internal
 */
final class RequestHolder
{
    private ?CsrfToken $token = null;
    private ?PreviousForm $form = null;

    /**
     * Sets the ones of the request, and returns the ones they replace.
     *
     * @return array{CsrfToken|null, PreviousForm|null}
     */
    public function swap(?CsrfToken $token, ?PreviousForm $form): array
    {
        $previous = [$this->token, $this->form];
        $this->token = $token;
        $this->form = $form;

        return $previous;
    }

    /** The token of the request being handled, or null outside one. */
    public function token(): ?CsrfToken
    {
        return $this->token;
    }

    /** The previous form of the request being handled, or null outside one. */
    public function form(): ?PreviousForm
    {
        return $this->form;
    }
}
