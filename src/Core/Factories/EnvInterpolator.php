<?php

namespace Touch\Core\Factories;

use Touch\Exceptions\InvalidConfigException;

/**
 * Replaces the references to environment variables in the values of the config, with the syntax of Docker Compose:
 * `${NAME}` and `${NAME:-default}`. The keys are left as they are. A run of `$` before a `{` is read in pairs, each
 * one a literal `$`, so `$${NAME}` is the text `${NAME}`; any other `$` is just a `$`.
 *
 * Anything else that starts with `${` is rejected: a typo must not reach the application as text. The messages name
 * the variable and the config key, never a value, which may be a secret.
 *
 * @internal
 */
final class EnvInterpolator
{
    /** The dollars, and then the reference if there is a well written one. A default holds no braces. */
    private const string PATTERN = '/(\$+)\{(?:([A-Za-z_][A-Za-z0-9_]*)(?::-([^{}]*))?\})?/';

    /*
     * The names of the request. A web server puts what it knows of each request among the variables: under FPM they
     * reach $_SERVER, getenv() and, with `E` in `variables_order`, $_ENV too. The client controls much of it, and the
     * config is read on every request, so these names are only read from the environment of the process.
     */

    /** The headers, the HTTP authentication and the TLS certificate of the client. */
    private const array REQUEST_PREFIXES = ['HTTP_', 'PHP_AUTH_', 'SSL_CLIENT_'];

    /**
     * Apache puts REDIRECT_ before the variables of a request it redirects internally, once for each redirect, and PHP
     * keeps under ORIG_ the ones it corrects. What is left without them says if the name is one of the request, so that
     * names of the application such as REDIRECT_URI are read.
     */
    private const array DERIVED_PREFIXES = ['REDIRECT_', 'ORIG_'];

    /**
     * The meta-variables of CGI (RFC 3875, section 4.1) and the ones that nginx, FPM and Apache add. Exact names: the
     * application may have its own REQUEST_TIMEOUT.
     */
    private const array REQUEST_NAMES = [
        'AUTH_TYPE',
        'CONTENT_LENGTH',
        'CONTENT_TYPE',
        'DOCUMENT_ARGS',
        'DOCUMENT_ROOT',
        'DOCUMENT_URI',
        'GATEWAY_INTERFACE',
        'HTTPS',
        'PATH_INFO',
        'PATH_TRANSLATED',
        'PHP_SELF',
        'QUERY_STRING',
        'QUERY_STRING_UNESCAPED',
        'REDIRECT_ERROR_NOTES',
        'REDIRECT_STATUS',
        'REDIRECT_URL',
        'REMOTE_ADDR',
        'REMOTE_HOST',
        'REMOTE_IDENT',
        'REMOTE_PORT',
        'REMOTE_USER',
        'REQUEST_METHOD',
        'REQUEST_SCHEME',
        'REQUEST_TIME',
        'REQUEST_TIME_FLOAT',
        'REQUEST_URI',
        'SCRIPT_FILENAME',
        'SCRIPT_NAME',
        'SCRIPT_URI',
        'SCRIPT_URL',
        'SERVER_ADDR',
        'SERVER_NAME',
        'SERVER_PORT',
        'SERVER_PROTOCOL',
        'SERVER_SIGNATURE',
        'SERVER_SOFTWARE',
        'SSL_TLS_SNI',
    ];

    /**
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     * @throws InvalidConfigException if a variable is missing and has no default, or a reference is not well written
     */
    public static function interpolate(array $values, string $prefix = ''): array
    {
        /** @var mixed $value */
        foreach ($values as $name => $value) {
            if (is_array($value)) {
                $values[$name] = self::interpolate($value, "{$prefix}{$name}.");
            } elseif (is_string($value)) {
                $values[$name] = self::replace($value, "{$prefix}{$name}");
            }
        }
        return $values;
    }

    private static function replace(string $text, string $key): string
    {
        $result = preg_replace_callback(
            self::PATTERN,
            static function (array $match) use ($key): string {
                $dollars = strlen($match[1]);
                $literal = str_repeat('$', intdiv($dollars, 2));
                // What follows the `{`: the reference and its `}`, or nothing if it is not well written
                $rest = substr($match[0], $dollars + 1);
                if ($dollars % 2 === 0) {
                    return "{$literal}{{$rest}";
                }
                $name = $match[2] ?? '';
                if ($name === '') {
                    throw new InvalidConfigException(
                        "Config '{$key}' has a '\${' that is not '\${NAME}' or '\${NAME:-default}' "
                        . "(write '\$\${' for a literal '\${')",
                        1,
                    );
                }
                $default = $match[3] ?? null;
                $value = self::variable($name);
                if ($default !== null && ($value === null || $value === '')) {
                    return $literal . $default;
                }
                return $literal . ($value ?? throw self::missing($name, $key));
            },
            $text,
            flags: PREG_UNMATCHED_AS_NULL,
        );

        return $result ?? throw new InvalidConfigException("Config '{$key}' cannot be read", 1);
    }

    private static function missing(string $name, string $key): InvalidConfigException
    {
        $hint = self::isOfRequest($name)
            ? ' (it is a name of the request, only read from the environment of the process)'
            : '';

        return new InvalidConfigException(
            "Environment variable '{$name}' is not set{$hint}, and config '{$key}' needs it",
            1,
        );
    }

    private static function isOfRequest(string $name): bool
    {
        // Checked before each prefix is removed: a second redirect gives REDIRECT_REDIRECT_URL
        while (!self::isListed($name)) {
            $prefix = array_find(self::DERIVED_PREFIXES, fn(string $prefix): bool => str_starts_with($name, $prefix));
            if ($prefix === null) {
                return false;
            }
            $name = substr($name, strlen($prefix));
        }
        return true;
    }

    private static function isListed(string $name): bool
    {
        if (in_array($name, self::REQUEST_NAMES, true)) {
            return true;
        }
        foreach (self::REQUEST_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * $_ENV, then $_SERVER and then getenv(), as Symfony does: with the `variables_order` of production, $_ENV is
     * empty. A name of the request skips the first two, and asks getenv() for the environment of the process only.
     */
    private static function variable(string $name): ?string
    {
        $ofRequest = self::isOfRequest($name);
        if (!$ofRequest) {
            if (isset($_ENV[$name]) && is_string($_ENV[$name])) {
                return $_ENV[$name];
            }
            if (isset($_SERVER[$name]) && is_string($_SERVER[$name])) {
                return $_SERVER[$name];
            }
        }
        $value = getenv($name, local_only: $ofRequest);

        return $value === false ? null : $value;
    }
}
