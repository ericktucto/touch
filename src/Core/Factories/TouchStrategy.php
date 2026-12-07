<?php

namespace Touch\Core\Factories;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Touch\Http\TouchStrategy as Strategy;

class TouchStrategy
{
    public static function create(ContainerInterface $container): Strategy
    {
        $strategy = new Strategy(
            $container->get(ResponseFactoryInterface::class),
            $container->get('config')->get('debug') === true,
        );
        $strategy->setContainer($container);
        return $strategy;
    }
}
