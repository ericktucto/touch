<?php

namespace Touch\Plugin\Session;

use Mezzio\Flash\FlashMessagesInterface;

/**
 * The errors and the values of the form sent in the previous request, an attribute of each request
 * (`PreviousForm::class`). FormMiddleware keeps them when a form is not valid, in flash messages apart from the ones of
 * the application, so they are gone after the next request that uses the session. The session is not opened until
 * old() or errors() are called.
 *
 * The values are what the client sent: escape them when you write them in a page.
 *
 * @api
 */
final class PreviousForm
{
    private const string FLASH_KEY = SessionKeys::PREVIOUS_FORM;

    /** @var array{errors: array<string, list<string>>, input: array<array-key, mixed>}|null */
    private ?array $form = null;

    /**
     * @internal The sessions plugin makes one for each request.
     */
    public function __construct(private readonly FlashMessagesInterface $flash) {}

    /**
     * The value sent in `$field`, or `$default` if it was not sent. Nested fields are asked for with `a.b`:
     * `address.city` for a field named `address[city]`. (PHP turns the dots of a field name into `_`, so one named
     * `address.city` arrives as `address_city`.)
     */
    public function old(string $field, mixed $default = null): mixed
    {
        $value = $this->form()['input'];
        foreach (explode('.', $field) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return $default;
            }
            $value = $value[$key];
        }
        return $value;
    }

    /**
     * The errors of `$field`, named as in ValidationException (`address.city`), or all of them by field.
     *
     * @return ($field is null ? array<string, list<string>> : list<string>)
     */
    public function errors(?string $field = null): array
    {
        $errors = $this->form()['errors'];

        return $field === null ? $errors : ($errors[$field] ?? []);
    }

    /**
     * Keeps a form for the next request.
     *
     * @internal FormMiddleware calls it.
     *
     * @param array<string, list<string>> $errors
     * @param array<array-key, mixed> $input Without what must not be saved.
     */
    public function remember(array $errors, array $input): void
    {
        // Mezzio's session passes what it saves through JSON, and a single invalid UTF-8 byte would turn all the
        // flash messages into null.
        $json = json_encode(['errors' => $errors, 'input' => $input], JSON_INVALID_UTF8_SUBSTITUTE);
        $this->flash->flash(self::FLASH_KEY, json_decode((string) $json, true));
    }

    /** @return array{errors: array<string, list<string>>, input: array<array-key, mixed>} */
    private function form(): array
    {
        if ($this->form === null) {
            /** @var array{errors: array<string, list<string>>, input: array<array-key, mixed>}|null $stored */
            $stored = $this->flash->getFlash(self::FLASH_KEY);
            $this->form = $stored ?? ['errors' => [], 'input' => []];
        }
        return $this->form;
    }
}
