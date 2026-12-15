<?php

namespace Touch\Http;

use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ServerRequestInterface;

class Request extends ServerRequest implements ServerRequestInterface
{
    public function query(?string $input = null, $default = null)
    {
        $query = $this->getQueryParams();

        if (is_null($input)) {
            return $query;
        }

        return $query[$input] ?? $default;
    }

    /**
     * Data sent by the client: the parsed body of a form (urlencoded or multipart, also in PUT and PATCH) or, when
     * there is none, the JSON body decoded to an array. Anything else gives an empty array.
     *
     * @return ($input is null ? array<array-key, mixed> : mixed)
     */
    public function body(?string $input = null, $default = null)
    {
        $data = $this->bodyData();

        if (is_null($input)) {
            return $data;
        }

        return array_key_exists($input, $data) ? $data[$input] : $default;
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

        $json = json_decode((string) $this->getBody(), true);

        return is_array($json) ? $json : [];
    }
}
