<?php

namespace Touch\Plugin\Session;

use Closure;

/**
 * Where another plugin, such as a debugger, subscribes to get the SessionReport of each request. The sessions plugin
 * does not know who listens. Without listeners no report is made.
 *
 * @internal
 */
final class SessionReporter
{
    /** @var list<Closure(SessionReport): void> */
    private array $listeners = [];

    /**
     * A listener must not throw: it runs in the `finally` of the sessions middleware, so its exception would replace
     * the response or the original one.
     *
     * @param Closure(SessionReport): void $listener
     */
    public function listen(Closure $listener): void
    {
        $this->listeners[] = $listener;
    }

    public function isListening(): bool
    {
        return $this->listeners !== [];
    }

    /** Middleware calls it once per request, after the session is saved or has failed. */
    public function report(SessionReport $report): void
    {
        foreach ($this->listeners as $listener) {
            $listener($report);
        }
    }
}
