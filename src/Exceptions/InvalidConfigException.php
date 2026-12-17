<?php

namespace Touch\Exceptions;

use Exception;

/**
 * The config file exists but its content is not valid: a missing or unknown `env`, a `debug` that is not a boolean, or
 * `definitions` that are not a list of existing files.
 *
 * @api
 */
class InvalidConfigException extends Exception {}
