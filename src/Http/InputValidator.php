<?php

namespace Touch\Http;

use Valitron\Validator;

/**
 * Validates an array of input data with Valitron and returns only the fields that have rules.
 *
 * The rules use the format of Valitron's `mapFieldRules()`: field name => list of rules. Names accept `a.b` for nested
 * values and `a.*.b` for every item of a list. Each field gets its own Valitron validator over all the data (so rules
 * like `equals` or `requiredWith` can see the other fields) and the errors of all fields are collected.
 *
 * `*` is expanded here to the items that arrived (`a.0.b`, `a.1.b`...) instead of using Valitron's: it skips 0, '' and
 * false inside a list, so `{"items": [{"price": 0}]}` would pass a `min` of 5. The error also tells which item failed.
 *
 * Request::validate() uses it with the data of the request; use it directly to validate data from anywhere else.
 *
 * @api
 */
final class InputValidator
{
    private const string INVALID = '{field} is invalid';

    private readonly Validator $validator;

    /** @param array<string, mixed> $rules */
    public function __construct(private readonly array $rules)
    {
        $this->validator = new Validator([]);
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed> The validated data, without the fields that have no rules
     * @throws ValidationException
     */
    public function validate(array $data): array
    {
        $errors = [];
        foreach ($this->rules as $field => $fieldRules) {
            [$names, $invalid] = self::expand($data, explode('.', $field));
            if ($names === [] && $invalid === []) {
                // No items: Valitron decides with the `*`, so `required` still fails when the list is missing.
                $names = [$field];
            }
            foreach ($names as $name) {
                foreach ($this->check($data, $name, $fieldRules) as $message) {
                    $errors[$name][] = $message;
                }
            }
            foreach ($invalid as $name) {
                // Several fields can go through the same value (`address.city`, `address.zip`): one message is enough.
                $name = $name === '' ? $field : $name;
                $errors[$name] ??= $this->invalid($name);
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return self::only($data, array_keys($this->rules));
    }

    /**
     * Turns the path of a rule into the names of the values it points to in $data. A value that has to be an array
     * for the path to go on (the `address` of `address.city`) and is something else is invalid, unless it is null or
     * missing. So is a `*` over keys with `.` or `*`, because their name would point to another value, which is the
     * one that would be validated, or with `%`, because Valitron uses the name in a printf format.
     *
     * @param list<string> $path
     * @param list<string> $walked
     * @return array{list<string>, list<string>} Names to validate and names of invalid values
     */
    private static function expand(mixed $value, array $path, array $walked = []): array
    {
        if ($path === [] || ($value === null && !in_array('*', $path, true))) {
            return [[implode('.', [...$walked, ...$path])], []];
        }
        if ($value === null) {
            return [[], []];
        }
        if (!is_array($value)) {
            return [[], [implode('.', $walked)]];
        }

        $key = array_shift($path);
        if ($key !== '*') {
            return self::expand($value[$key] ?? null, $path, [...$walked, $key]);
        }

        $names = $invalid = [];
        foreach ($value as $name => $item) {
            if (strpbrk((string) $name, '.*%') !== false) {
                return [[], [implode('.', $walked)]];
            }
            [$itemNames, $itemInvalid] = self::expand($item, $path, [...$walked, (string) $name]);
            array_push($names, ...$itemNames);
            array_push($invalid, ...$itemInvalid);
        }

        return [$names, $invalid];
    }

    /**
     * @param array<array-key, mixed> $data
     * @return list<string>
     */
    private function check(array $data, string $name, mixed $fieldRules): array
    {
        $validator = $this->validator->withData($data);
        $validator->mapFieldRules($name, $fieldRules);

        try {
            $validator->validate();
        } catch (\TypeError|\ValueError $error) {
            // Some of Valitron's rules throw instead of failing with input they do not expect: an array for alpha,
            // regex or date ({"name": ["x"]}), a NUL byte for dateFormat. That is invalid input, not a bug. An error
            // from anywhere else (a rule added with Validator::addRule()) is a bug and must surface.
            if ($error->getFile() !== (new \ReflectionClass(Validator::class))->getFileName()) {
                throw $error;
            }
            return $this->invalid($name);
        }

        /** @var array<string, list<string>> $errors */
        $errors = $validator->errors();

        return $errors[$name] ?? [];
    }

    /** @return list<string> */
    private function invalid(string $name): array
    {
        $validator = $this->validator->withData([]);
        $validator->error($name, self::INVALID);
        /** @var array<string, list<string>> $errors */
        $errors = $validator->errors();

        return $errors[$name] ?? [];
    }

    /**
     * Keeps only the given fields. When a field has rules for itself and for a part of it (`address` and
     * `address.city`) only the more specific one is kept, so a validated `address` does not let the rest of what the
     * client sent through.
     *
     * @param array<array-key, mixed> $data
     * @param list<string> $fields
     * @return array<array-key, mixed>
     */
    private static function only(array $data, array $fields): array
    {
        $kept = [];
        foreach ($fields as $field) {
            foreach ($fields as $other) {
                if (str_starts_with($other, $field . '.')) {
                    continue 2;
                }
            }
            $kept = array_replace_recursive($kept, self::pick($data, explode('.', $field)));
        }

        return $kept;
    }

    /**
     * The part of $data that a path points to, with the same structure. A missing key gives nothing, while a `null`
     * is kept, also when the path goes on (`address.city` with a null `address`).
     *
     * @param array<array-key, mixed> $data
     * @param non-empty-list<string> $path
     * @return array<array-key, mixed>
     */
    private static function pick(array $data, array $path): array
    {
        $key = array_shift($path);

        if ($key === '*') {
            $picked = [];
            foreach ($data as $name => $value) {
                $picked[$name] = is_array($value) && $path !== [] ? self::pick($value, $path) : $value;
            }
            return $picked;
        }

        if (!array_key_exists($key, $data)) {
            return [];
        }
        $value = $data[$key];

        return [$key => is_array($value) && $path !== [] ? self::pick($value, $path) : $value];
    }
}
