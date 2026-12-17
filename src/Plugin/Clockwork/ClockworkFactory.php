<?php

namespace Touch\Plugin\Clockwork;

use Clockwork\Support\Vanilla\Clockwork;

/**
 * Starts Clockwork with Touch's defaults under the options of the provider. It is a class and not a closure so
 * that PHP-DI can compile the container: it cannot compile a closure that uses `$this`.
 *
 * @internal
 */
final class ClockworkFactory
{
    /**
     * @param array<string, mixed> $options Clockwork vanilla options, shallow-merged over Touch's own.
     */
    public static function create(array $options): Clockwork
    {
        return Clockwork::init(array_merge([
            'enable' => true,
            'register_helpers' => true,
            'web' => ['enable' => '/clockwork', 'path' => false],
        ], $options));
    }
}
