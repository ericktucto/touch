<?php

namespace Touch\Core\Clockwork\Laravel;

use Illuminate\Contracts\Events\Dispatcher as IDispatcher;
use Illuminate\Database\Events\QueryExecuted;
use League\Event\EventDispatcher;

class Dispatcher implements IDispatcher
{
    protected EventDispatcher $dispatcher;

    public function __construct()
    {
        $this->dispatcher = new EventDispatcher();
    }

    #[\Override]
    public function dispatch($event, $payload = [], $halt = false)
    {
        if ($this->hasListeners($event)) {
            if (is_string($event)) {
                $pattern = [];
                preg_match("/(eloquent\.\w*:)\ (.*)/", $event, $pattern);
                $this->dispatcher->dispatch(new EloquentEvent("{$pattern[1]} *", $payload));
            } elseif ($event instanceof QueryExecuted) {
                $this->dispatcher->dispatch(new QueryEvent($event));
            }
        }
    }

    #[\Override]
    public function until($event, $payload = [])
    {
        return $this->dispatch($event, $payload, true);
    }

    #[\Override]
    public function flush($event): void
    {
        $this->dispatch($event . "_pushed");
    }

    #[\Override]
    public function forget($event): void {}

    #[\Override]
    public function forgetPushed(): void {}

    #[\Override]
    public function hasListeners($eventName): bool
    {
        if (is_string($eventName)) {
            return str_contains($eventName, "eloquent");
        }
        return $eventName instanceof QueryExecuted;
    }

    #[\Override]
    public function listen($events, $listener = null): void
    {
        $events = is_string($events) ? [$events] : $events;
        if (is_array($events)) {
            foreach ($events as $event) {
                $this->dispatcher->subscribeTo($event, $listener);
            }
        }
    }

    #[\Override]
    public function push($event, $payload = []): void
    {
        $this->listen($event . "_pushed", fn() => $this->dispatch($event, $payload));
    }

    #[\Override]
    public function subscribe($subscriber): void {}
}
