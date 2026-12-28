<?php

namespace Touch\Http;

use GuzzleHttp\Psr7\ServerRequest;
use JsonException;
use League\Route\Http\Exception\BadRequestException;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

/**
 * The request of the current call: Guzzle's server request with helpers to read the query, the body and to validate
 * them. It is immutable, as any PSR-7 request: the `with*()` methods give a copy that is a `Request` too.
 *
 * @api
 */
final class Request extends ServerRequest implements ServerRequestInterface
{
    /**
     * Attribute with the exception to answer instead of running a route, for a request that could not be read.
     *
     * @internal It is how the request factory tells the router to answer 400: not a way for your code to do it.
     */
    public const string REJECTION = 'touch.rejection';

    /**
     * The query string: all of it as an array, or the value of `$input` (`$default` when it is not there).
     *
     * @return ($input is null ? array<array-key, mixed> : mixed)
     */
    public function query(?string $input = null, mixed $default = null): mixed
    {
        $query = $this->getQueryParams();

        if (is_null($input)) {
            return $query;
        }

        return $query[$input] ?? $default;
    }

    /**
     * Data sent by the client: the parsed body of a form (urlencoded or multipart, also in PUT and PATCH) or, when
     * there is none, the JSON body decoded to an array. Anything else gives an empty array, except a body that is not
     * valid JSON when the Content-Type says it is (`application/json` or `application/*+json`): that is an error. An
     * empty one is not.
     *
     * @return ($input is null ? array<array-key, mixed> : mixed)
     * @throws BadRequestException With a 400 when the Content-Type says JSON and the body cannot be decoded
     */
    public function body(?string $input = null, mixed $default = null): mixed
    {
        $data = $this->bodyData();

        if (is_null($input)) {
            return $data;
        }

        return array_key_exists($input, $data) ? $data[$input] : $default;
    }

    /**
     * Validates the data of the request (the body by default, or the array given, such as `$request->query()`) with
     * Valitron rules in the format of `mapFieldRules()`: field => list of rules. Fields accept `a.b` for nested values
     * and `a.*.b` for each item of a list. Returns only the fields that have rules.
     *
     * @param array<string, mixed> $rules
     * @param array<array-key, mixed>|null $data
     * @return array<array-key, mixed>
     * @throws BadRequestException With a 400 when the body is read and it is malformed JSON, as in body()
     * @throws ValidationException With a 422 and the errors of every field when something is not valid
     */
    public function validate(array $rules, ?array $data = null): array
    {
        return (new InputValidator($rules))->validate($data ?? $this->body());
    }

    /**
     * The IP of the client: the one a proxy of the `trusted_proxies` config key gives in `X-Forwarded-For` or, without
     * it, the `REMOTE_ADDR` that PHP saw (`''` if there is none). An IPv4 inside an IPv6 is given as IPv4.
     */
    public function clientIp(): string
    {
        $ip = $this->getAttribute(TrustedProxies::CLIENT_IP) ?? $this->getServerParams()['REMOTE_ADDR'] ?? '';

        return is_string($ip) ? TrustedProxies::unmapped($ip) : '';
    }

    // Guzzle types the result of these as PSR-7 interfaces, so a chained call loses body(), validate() and the rest of
    // Request. They do the same as Guzzle's, only the return type is narrower: see copy().
    // The parameters keep Guzzle's names, so named arguments work as before. PSR-7 calls the first one of
    // withAttribute(), withoutAttribute() and the header methods `$name` and Guzzle `$attribute` or `$header`: psalm
    // reports a ParamNameMismatch whichever name is used, so it is suppressed in those five methods only.

    #[\Override]
    public function withUploadedFiles(array $uploadedFiles): static
    {
        return $this->copy(parent::withUploadedFiles($uploadedFiles));
    }

    #[\Override]
    public function withCookieParams(array $cookies): static
    {
        return $this->copy(parent::withCookieParams($cookies));
    }

    #[\Override]
    public function withQueryParams(array $query): static
    {
        return $this->copy(parent::withQueryParams($query));
    }

    #[\Override]
    public function withParsedBody($data): static
    {
        return $this->copy(parent::withParsedBody($data));
    }

    /** @psalm-suppress ParamNameMismatch PSR-7 and Guzzle name the parameter differently */
    #[\Override]
    public function withAttribute($attribute, $value): static
    {
        return $this->copy(parent::withAttribute($attribute, $value));
    }

    /** @psalm-suppress ParamNameMismatch PSR-7 and Guzzle name the parameter differently */
    #[\Override]
    public function withoutAttribute($attribute): static
    {
        return $this->copy(parent::withoutAttribute($attribute));
    }

    #[\Override]
    public function withRequestTarget($requestTarget): static
    {
        return $this->copy(parent::withRequestTarget($requestTarget));
    }

    #[\Override]
    public function withMethod($method): static
    {
        return $this->copy(parent::withMethod($method));
    }

    #[\Override]
    public function withUri(UriInterface $uri, $preserveHost = false): static
    {
        return $this->copy(parent::withUri($uri, $preserveHost));
    }

    #[\Override]
    public function withProtocolVersion($version): static
    {
        return $this->copy(parent::withProtocolVersion($version));
    }

    /** @psalm-suppress ParamNameMismatch PSR-7 and Guzzle name the parameter differently */
    #[\Override]
    public function withHeader($header, $value): static
    {
        return $this->copy(parent::withHeader($header, $value));
    }

    /** @psalm-suppress ParamNameMismatch PSR-7 and Guzzle name the parameter differently */
    #[\Override]
    public function withAddedHeader($header, $value): static
    {
        return $this->copy(parent::withAddedHeader($header, $value));
    }

    /** @psalm-suppress ParamNameMismatch PSR-7 and Guzzle name the parameter differently */
    #[\Override]
    public function withoutHeader($header): static
    {
        return $this->copy(parent::withoutHeader($header));
    }

    #[\Override]
    public function withBody(StreamInterface $body): static
    {
        return $this->copy(parent::withBody($body));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function bodyData(): array
    {
        $parsed = $this->getParsedBody();

        if (is_array($parsed) && $parsed !== []) {
            return $parsed;
        }

        $raw = (string) $this->getBody();

        if (!$this->saysJson()) {
            $json = json_decode($raw, true);
        } elseif (trim($raw, " \t\n\r") === '') {
            return [];
        } else {
            try {
                $json = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new BadRequestException('The JSON body is malformed: ' . $exception->getMessage(), $exception);
            }
        }

        return is_array($json) ? $json : [];
    }

    /** Whether the media type of the Content-Type is `application/json` or has the `+json` suffix (RFC 6839). */
    private function saysJson(): bool
    {
        $type = trim(explode(';', $this->getHeaderLine('Content-Type'), 2)[0]);

        return preg_match('~^application/([^/]+\+)?json$~i', $type) === 1;
    }

    /**
     * Guzzle clones `$this` in every `with*()` (or returns `$this`), so the copy is a Request too.
     */
    private function copy(MessageInterface $copy): static
    {
        assert($copy instanceof static);

        return $copy;
    }
}
