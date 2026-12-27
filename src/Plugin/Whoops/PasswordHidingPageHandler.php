<?php

namespace Touch\Plugin\Whoops;

use Touch\Http\PasswordRule;
use Whoops\Handler\PrettyPageHandler;

/**
 * The page of Whoops without the passwords of $_GET, $_POST, $_COOKIE, $_SESSION, $_SERVER and $_ENV: the values
 * whose name contains `pass`. Whoops can only hide keys of the first level, so an array with such a name at any level
 * is hidden as a whole. Of $_SERVER it also hides any value with a password parameter in it (as the query string, the
 * URI, the referer and the Cookie header may have) and a Basic Authorization header, which carries one. The arguments
 * of the stack frames are not filtered.
 *
 * @internal
 */
final class PasswordHidingPageHandler extends PrettyPageHandler
{
    /** A `name=value` pair of a query string, a Cookie header or a DSN whose name contains `pass`. */
    private const string PARAMETER = '/(?:^|[?&;])[^=&;?]*pass[^=&;?]*=/i';

    /** The headers where PHP leaves the Authorization of a request. */
    private const array AUTHORIZATION = ['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'];

    #[\Override]
    public function handle()
    {
        // Whoops can add hidden keys but not remove them, so they go to a copy: in a long running process, the ones of
        // a request must not be hidden in the next ones.
        $page = clone $this;
        $page->hidePasswords();
        return $page->draw();
    }

    private function draw(): ?int
    {
        return parent::handle();
    }

    // Not in the constructor: the superglobals to read are the ones of the error, and the session starts later.
    private function hidePasswords(): void
    {
        $superglobals = [
            '_GET' => $_GET,
            '_POST' => $_POST,
            '_COOKIE' => $_COOKIE,
            '_SESSION' => $_SESSION ?? [],
            '_SERVER' => $_SERVER,
            '_ENV' => $_ENV,
        ];
        foreach ($superglobals as $superglobal => $values) {
            foreach ($values as $key => $value) {
                if (
                    PasswordRule::matches($key)
                    || (is_array($value) && $this->hasPasswordKey($value))
                    || ($superglobal === '_SERVER' && $this->hasPasswordParameter($value))
                    || ($superglobal === '_SERVER' && $this->isBasicAuthorization($key, $value))
                ) {
                    $this->blacklist($superglobal, (string) $key);
                }
            }
        }
    }

    /** @param array<array-key, mixed> $data */
    private function hasPasswordKey(array $data): bool
    {
        foreach ($data as $key => $value) {
            if (PasswordRule::matches($key) || (is_array($value) && $this->hasPasswordKey($value))) {
                return true;
            }
        }
        return false;
    }

    private function isBasicAuthorization(int|string $key, mixed $value): bool
    {
        return in_array($key, self::AUTHORIZATION, true)
            && is_string($value)
            && preg_match('/^\s*basic\s/i', $value) === 1;
    }

    private function hasPasswordParameter(mixed $value): bool
    {
        return is_string($value) && preg_match(self::PARAMETER, urldecode($value)) === 1;
    }
}
