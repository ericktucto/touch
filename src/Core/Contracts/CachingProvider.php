<?php

namespace Touch\Core\Contracts;

/**
 * A service provider that keeps files that can be deleted at any time, because they are made again when needed,
 * such as compiled templates. A deploy can empty their folders.
 *
 * A new need, such as marking folders or purging them by age, goes in a new interface: adding a method to this one
 * would break the providers that implement it.
 *
 * @api
 */
interface CachingProvider extends ServiceProvider
{
    /**
     * Absolute paths: a relative one is read against the current directory, which is not the same for the web server
     * and for a command.
     *
     * @return list<string> the folders whose contents can be deleted; [] when there is no cache
     */
    public function cacheDirectories(): array;
}
