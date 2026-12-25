<?php

namespace Touch\Plugin\Session;

/**
 * What a request did with its session, once saved. `before` and `after` are the data of the application, without the
 * keys that Mezzio's flash messages and Touch keep in the session. A request that did not open the session has
 * everything empty or false, except `nonLocking`, which is configuration, and `failed` when opening it threw.
 *
 * The session was saved if it `changed` and not `failed`, there was nothing to save without `changed`, and it was not
 * saved if it `failed`. A route that throws is answered with a `500` whose session is saved as any other.
 *
 * @internal
 */
final readonly class SessionReport
{
    /**
     * @param bool $failed True if opening or saving the session threw: the changes are lost. With `opened` false, it
     *        could not be opened.
     * @param string $id The id of the session that the server keeps for the client after the response, `''` if there is
     *        none, also when the cookie had an id the server does not know (Persistence::replaceUnknownId()): the
     *        client keeps it, but there is no session behind it. If `failed`, the id of the session that was opened
     *        (the cookie the client already had), or `''`.
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param array<array-key, mixed> $flashNow The flash messages of this request.
     * @param array<array-key, mixed> $flashNext The ones left for the next request.
     * @param array{errors: array<string, list<string>>, input: array<array-key, mixed>}|null $formNow The previous form
     *        of this request.
     * @param array{errors: array<string, list<string>>, input: array<array-key, mixed>}|null $formNext The one left for
     *        the next request.
     */
    public function __construct(
        public bool $opened = false,
        public bool $changed = false,
        public bool $failed = false,
        public bool $regenerated = false,
        public string $id = '',
        public bool $nonLocking = false,
        public array $before = [],
        public array $after = [],
        public array $flashNow = [],
        public array $flashNext = [],
        public ?array $formNow = null,
        public ?array $formNext = null,
    ) {}
}
