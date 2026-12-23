<?php

namespace Touch\Plugin\Session;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The Twig functions `csrf_token()` and `csrf_field()`.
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
            new TwigFunction('csrf_token', fn(): string => $this->holder->token()->value()),
            new TwigFunction('csrf_field', fn(): string => $this->holder->token()->field(), ['is_safe' => ['html']]),
        ];
    }
}
