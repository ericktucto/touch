<?php

namespace Touch\Plugin\Session;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The Twig functions `csrf_token()` and `csrf_field()`. Without the token of a request, as on the error page of a
 * session that could not be saved, they give `''`: a layout that uses them is still drawn, and a form sent without
 * the token gets the 403 of CsrfMiddleware.
 *
 * @internal
 */
final class CsrfExtension extends AbstractExtension
{
    public function __construct(private readonly CsrfTokenHolder $holder) {}

    #[\Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('csrf_token', fn(): string => $this->holder->token()?->value() ?? ''),
            new TwigFunction(
                'csrf_field',
                fn(): string => $this->holder->token()?->field() ?? '',
                ['is_safe' => ['html']],
            ),
        ];
    }
}
