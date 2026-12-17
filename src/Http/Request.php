<?php

namespace Touch\Http;

use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The request of the current call: Guzzle's server request with helpers to read the query, the body and to validate
 * them.
 *
 * @api
 */
final class Request extends ServerRequest implements ServerRequestInterface
{
    /**
     * Attribute with the exception to answer instead of running a route, for a request that could not be read.
     *
     * @internal It is how the request factory tells the router to answer 400: not a way for your code to do it.
     */
    public const string REJECTION = 'touch.rejection';

    /**
     * The query string: all of it as an array, or the value of `$input` (`$default` when it is not there).
     *
     * @return ($input is null ? array<array-key, mixed> : mixed)
     */
    public function query(?string $input = null, mixed $default = null): mixed
    {
        $query = $this->getQueryParams();

        if (is_null($input)) {
            return $query;
        }

        return $query[$input] ?? $default;
    }

    /**
     * Data sent by the client: the parsed body of a form (urlencoded or multipart, also in PUT and PATCH) or, when
     * there is none, the JSON body decoded to an array. Anything else gives an empty array.
     *
     * @return ($input is null ? array<array-key, mixed> : mixed)
     */
    public function body(?string $input = null, mixed $default = null): mixed
    {
        $data = $this->bodyData();

        if (is_null($input)) {
            return $data;
        }

        return array_key_exists($input, $data) ? $data[$input] : $default;
    }

    /**
     * Validates the data of the request (the body by default, or the array given, such as `$request->query()`) with
     * Valitron rules in the format of `mapFieldRules()`: field => list of rules. Fields accept `a.b` for nested values
     * and `a.*.b` for each item of a list. Returns only the fields that have rules.
     *
     * @param array<string, mixed> $rules
     * @param array<array-key, mixed>|null $data
     * @return array<array-key, mixed>
     * @throws ValidationException With a 422 and the errors of every field when something is not valid
     */
    public function validate(array $rules, ?array $data = null): array
    {
        return (new InputValidator($rules))->validate($data ?? $this->body());
    }

    /**
     * @return array<array-key, mixed>
     */
    private function bodyData(): array
    {
        $parsed = $this->getParsedBody();

        if (is_array($parsed) && $parsed !== []) {
            return $parsed;
        }

        $json = json_decode((string) $this->getBody(), true);

        return is_array($json) ? $json : [];
    }
}
