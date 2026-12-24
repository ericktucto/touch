<?php

namespace Touch\Plugin\Session;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The Twig functions for forms: `csrf_token()`, `csrf_field()`, `old()` and `errors()`. Outside a request, as on the
 * error page of a session that could not be saved, a layout that uses them is still drawn: the CSRF ones give `''` (a
 * form sent without the token gets the 403 of CsrfMiddleware), `old()` gives its default and `errors()` gives `[]`.
 *
 * What `old()` returns was sent by the client, so Twig escapes it.
 *
 * @internal
 */
final class FormExtension extends AbstractExtension
{
    public function __construct(private readonly RequestHolder $holder) {}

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
            new TwigFunction('old', function (string $field, mixed $default = null): mixed {
                $form = $this->holder->form();

                return $form === null ? $default : $form->old($field, $default);
            }),
            new TwigFunction(
                'errors',
                fn(?string $field = null): array => $this->holder->form()?->errors($field) ?? [],
            ),
        ];
    }
}
