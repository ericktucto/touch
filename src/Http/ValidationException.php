<?php

namespace Touch\Http;

use League\Route\Http\Exception as HttpException;

/**
 * The data sent by the client is not valid: answers `422 Unprocessable Entity` with the errors of each field in the
 * `errors` member of the problem+json body. Request::validate() throws it, and it can also be thrown by hand for rules
 * that need the application (an email that is already registered).
 *
 * The message is optional; when given it goes in `detail` and is meant for the client.
 *
 * @api
 */
class ValidationException extends HttpException
{
    /** @param array<string, list<string>> $errors Field name => messages for that field */
    public function __construct(private readonly array $errors, string $message = '', ?\Exception $previous = null)
    {
        parent::__construct(422, $message, $previous);
    }

    /** @return array<string, list<string>> Field name => messages for that field */
    public function errors(): array
    {
        return $this->errors;
    }
}
