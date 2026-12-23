<?php

/**
 * Front controller of the PHP built-in server that ErrorPagesTest starts: a real Touch application with the error
 * pages of the Twig plugin.
 */

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Plugin\Twig\TwigProvider;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$kernel = new Kernel(dirname(__DIR__) . '/production.yml');
$kernel->getBuilder()->addDefinitions([LoggerInterface::class => new NullLogger()]);
$kernel->addProvider(new TwigProvider(errorPages: true));
$app = Application::create($kernel);

$app->route()->get('/boom', function (): never {
    throw new RuntimeException('SQLSTATE secret');
});

$app->run();
