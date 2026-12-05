<?php

namespace Touch\Exceptions;

use Exception;

class BadStructBasicConfig extends Exception
{
    public function __construct($message = "", $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
