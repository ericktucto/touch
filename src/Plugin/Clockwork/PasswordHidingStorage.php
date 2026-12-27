<?php

namespace Touch\Plugin\Clockwork;

use Clockwork\Request\Request;
use Clockwork\Storage\Search;
use Clockwork\Storage\StorageInterface;
use Touch\Http\PasswordRule;

/**
 * Hides the passwords of the request data before the storage of Clockwork saves it. Clockwork only looks at the first
 * level of the arrays, is case sensitive and saves the body of a form as it was sent. Being at the storage, it does not
 * depend on the order of the data sources.
 *
 * It cleans the query (also in the URI and URL), the post data, the body, the cookies and the session data. A body that
 * is a string is only parsed if its content type is urlencoded; any other one is hidden as a whole if it contains
 * `pass`. Headers, user data and database queries are saved as they are.
 *
 * @internal
 */
final class PasswordHidingStorage implements StorageInterface
{
    public function __construct(private readonly StorageInterface $storage) {}

    #[\Override]
    public function all(?Search $search = null): mixed
    {
        return $this->storage->all($search);
    }

    #[\Override]
    public function find($id): mixed
    {
        return $this->storage->find($id);
    }

    #[\Override]
    public function latest(?Search $search = null): mixed
    {
        return $this->storage->latest($search);
    }

    #[\Override]
    public function previous($id, $count = null, ?Search $search = null): mixed
    {
        return $this->storage->previous($id, $count, $search);
    }

    #[\Override]
    public function next($id, $count = null, ?Search $search = null): mixed
    {
        return $this->storage->next($id, $count, $search);
    }

    #[\Override]
    public function store(Request $request): mixed
    {
        $this->clean($request);
        return $this->storage->store($request);
    }

    #[\Override]
    public function update(Request $request): mixed
    {
        $this->clean($request);
        return $this->storage->update($request);
    }

    #[\Override]
    public function cleanup(mixed ...$arguments): mixed
    {
        // The interface declares none, but FileStorage takes `$force`.
        return $this->storage->cleanup(...$arguments);
    }

    private function clean(Request $request): void
    {
        // Before the body: its content type is read from the headers, which are not changed.
        $request->requestData = $this->body($request->requestData, (array) $request->headers);
        $request->getData = $this->hide($request->getData);
        $request->postData = $this->hide($request->postData);
        $request->sessionData = $this->hide($request->sessionData);
        $request->cookies = $this->hide($request->cookies);
        $request->uri = $this->address($request->uri);
        $request->url = $this->address($request->url);
    }

    private function hide(mixed $data): mixed
    {
        return is_array($data) ? PasswordFilter::hide($data) : $data;
    }

    /**
     * @param array<array-key, mixed> $headers Name => list of values.
     */
    private function body(mixed $body, array $headers): mixed
    {
        if (!is_string($body) || $body === '') {
            return $this->hide($body);
        }
        if (!$this->isUrlencoded($headers)) {
            // There is no telling where a password starts or ends in it.
            return PasswordRule::matches($body) ? PasswordFilter::HIDDEN : $body;
        }
        $data = [];
        // Silenced: past max_input_vars it warns and drops the rest, and PHP has already warned about this request.
        @parse_str($body, $data);
        return PasswordFilter::hide($data);
    }

    /**
     * @param array<array-key, mixed> $headers
     */
    private function isUrlencoded(array $headers): bool
    {
        // Clockwork names it `Content-Type` from the globals and `Content-type` from the PSR-7 request.
        foreach ($headers as $name => $values) {
            if (strcasecmp((string) $name, 'Content-Type') !== 0) {
                continue;
            }
            $type = implode(',', array_filter((array) $values, is_string(...)));
            // The media type ends where PHP ends it to decide how to read the body.
            return strtolower(preg_split('/[;, ]/', $type)[0] ?? '') === 'application/x-www-form-urlencoded';
        }
        return false;
    }

    /**
     * A URI or URL with the values of its password parameters hidden. The rest is left as it was sent.
     */
    private function address(mixed $address): mixed
    {
        if (!is_string($address) || ($start = strpos($address, '?')) === false) {
            return $address;
        }
        $query = substr($address, $start + 1);
        $pairs = [];
        foreach (explode('&', $query) as $pair) {
            $parts = explode('=', $pair, 2);
            $hidden = count($parts) === 2 && PasswordRule::matches(urldecode($parts[0]));
            $pairs[] = $hidden ? $parts[0] . '=' . PasswordFilter::HIDDEN : $pair;
        }
        return substr($address, 0, $start + 1) . implode('&', $pairs);
    }
}
