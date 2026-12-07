<?php

namespace Touch\Http;

use League\Route\Http\Exception\MethodNotAllowedException;
use League\Route\Strategy\JsonStrategy;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;

/** @api */
class TouchStrategy extends JsonStrategy
{
    public function __construct(
        ResponseFactoryInterface $responseFactory,
        protected bool $debug = false,
        int $jsonFlags = 0,
    ) {
        parent::__construct($responseFactory, $jsonFlags);
    }

    #[\Override]
    public function getThrowableHandler(): MiddlewareInterface
    {
        return new ThrowableHandler($this->responseFactory, $this->debug);
    }

    /**
     * league/route only gets the allowed methods as the exception's Allow header, built with implode(', ').
     */
    #[\Override]
    public function getMethodNotAllowedDecorator(MethodNotAllowedException $exception): MiddlewareInterface
    {
        $allowed = explode(', ', $exception->getHeaders()['Allow'] ?? '');
        return parent::getMethodNotAllowedDecorator(new MethodNotAllowedException(self::allowed($allowed)));
    }

    #[\Override]
    public function getOptionsCallable(array $methods): callable
    {
        return parent::getOptionsCallable(self::allowed($methods));
    }

    /**
     * The Allow header lists every method the path supports (RFC 9110, section 10.2.1). league/route leaves out HEAD,
     * which FastRoute answers with the GET route, and OPTIONS in the OPTIONS response it generates.
     *
     * @param array<array-key, string> $methods
     * @return list<string>
     */
    private static function allowed(array $methods): array
    {
        $allowed = [];
        foreach ($methods as $method) {
            $allowed[] = $method;
            if ($method === 'GET' && !in_array('HEAD', $methods, true)) {
                $allowed[] = 'HEAD';
            }
        }
        if (!in_array('OPTIONS', $allowed, true)) {
            $allowed[] = 'OPTIONS';
        }
        return $allowed;
    }
}
