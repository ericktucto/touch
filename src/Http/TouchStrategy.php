<?php

namespace Touch\Http;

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
}
