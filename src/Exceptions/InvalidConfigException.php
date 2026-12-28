<?php

namespace Touch\Exceptions;

use Exception;

/**
 * The config file exists but its content is not valid: a missing or unknown `env`, a `debug` that is not a boolean,
 * `definitions` that are not a list of existing files, a `trusted_proxies` that is not a list of IPs and ranges, or an
 * environment variable reference that is not well written or names a variable that is not set and has no default.
 *
 * @api
 */
class InvalidConfigException extends Exception {}
