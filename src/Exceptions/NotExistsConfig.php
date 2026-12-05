<?php

namespace Touch\Exceptions;

use Exception;

class NotExistsConfig extends Exception
{
    public function __construct(
        $message = "Not exists config.yml on root project.",
        $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
