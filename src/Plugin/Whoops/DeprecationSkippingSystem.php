<?php

namespace Touch\Plugin\Whoops;

use Whoops\Util\SystemFacade;

/**
 * Registers the error handler of Whoops without the deprecations. Whoops turns every error it gets into an exception,
 * and a deprecation of a library must not be a 500: PHP handles them as usual, so they are logged (with `log_errors`)
 * and the code goes on.
 *
 * @internal
 */
final class DeprecationSkippingSystem extends SystemFacade
{
    #[\Override]
    public function setErrorHandler(callable $handler, $types = 'use-php-defaults')
    {
        if ($types === 'use-php-defaults') {
            $types = E_ALL & ~(E_DEPRECATED | E_USER_DEPRECATED);
        }
        return parent::setErrorHandler($handler, $types);
    }
}
