<?php

namespace Touch\Plugin\Session;

use Mezzio\Session\InitializePersistenceIdInterface;
use Mezzio\Session\SessionPersistenceInterface;

/**
 * A session persistence of Mezzio that also tells Middleware what the request did with its session. It serves one
 * request: Persistence for PHP's sessions, CachePersistence for a PSR-6 cache.
 *
 * @internal
 */
interface TrackedPersistence extends InitializePersistenceIdInterface, SessionPersistenceInterface
{
    /** True once the session of this request has been read, with or without a cookie. */
    public function isUsed(): bool;

    /**
     * A copy of the data of the session as it was opened, or null if it was not opened or nothing is reported.
     *
     * @return array<string, mixed>|null
     */
    public function initialData(): ?array;

    /**
     * The id the client has after a response whose session was saved without errors, `''` if it has none. Null if the
     * session was not opened or not saved, or nothing is reported.
     */
    public function savedId(): ?string;

    /** True if the last attempt to open the session threw. */
    public function openFailed(): bool;
}
