<?php

namespace Touch\Plugin\Session;

use Mezzio\Flash\FlashMessages;
use Mezzio\Flash\FlashMessagesInterface;
use Mezzio\Session\SessionInterface;

/**
 * Mezzio's flash messages, created on first use. FlashMessages reads the session as soon as it is created, and
 * FlashMessageMiddleware creates it on every request, which would open the session of routes that never use it.
 * Creating it is also what ages the messages, so Middleware calls load() when a request used the session: a message
 * lasts until the next request that uses the session.
 *
 * @internal
 */
final class LazyFlashMessages implements FlashMessagesInterface
{
    private ?FlashMessagesInterface $messages = null;

    private function __construct(private readonly SessionInterface $session, private readonly string $sessionKey) {}

    #[\Override]
    public static function createFromSession(
        SessionInterface $session,
        string $sessionKey = FlashMessagesInterface::FLASH_NEXT,
    ): FlashMessagesInterface {
        return new self($session, $sessionKey);
    }

    /** Creates Mezzio's messages, if nothing did yet: it takes the stored ones out of the session. */
    public function load(): void
    {
        $this->messages();
    }

    /**
     * The messages of this request, or none if nothing created them: unlike getFlashes(), it does not open the session.
     *
     * @return array<array-key, mixed>
     */
    public function loadedFlashes(): array
    {
        return $this->messages?->getFlashes() ?? [];
    }

    #[\Override]
    public function flash(string $key, $value, int $hops = 1): void
    {
        $this->messages()->flash($key, $value, $hops);
    }

    #[\Override]
    public function flashNow(string $key, $value, int $hops = 1): void
    {
        $this->messages()->flashNow($key, $value, $hops);
    }

    #[\Override]
    public function getFlash(string $key, $default = null): mixed
    {
        return $this->messages()->getFlash($key, $default);
    }

    #[\Override]
    public function getFlashes(): array
    {
        return $this->messages()->getFlashes();
    }

    #[\Override]
    public function clearFlash(): void
    {
        $this->messages()->clearFlash();
    }

    #[\Override]
    public function prolongFlash(): void
    {
        $this->messages()->prolongFlash();
    }

    private function messages(): FlashMessagesInterface
    {
        return $this->messages ??= FlashMessages::createFromSession($this->session, $this->sessionKey);
    }
}
