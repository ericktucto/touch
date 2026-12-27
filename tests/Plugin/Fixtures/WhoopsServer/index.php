<?php

/**
 * Front controller of the PHP built-in server that WhoopsServerTest starts: a real Touch application with the Whoops
 * plugin. TOUCH_CONFIG picks the config (with or without debug) and TOUCH_TWIG_PAGES adds the error pages of Twig.
 */

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Plugin\Twig\TwigProvider;
use Touch\Plugin\Whoops\WhoopsProvider;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$kernel = new Kernel(dirname(__DIR__) . '/' . getenv('TOUCH_CONFIG'));
$kernel->getBuilder()->addDefinitions([LoggerInterface::class => new NullLogger()]);
$kernel->addProvider(new WhoopsProvider());
if (getenv('TOUCH_TWIG_PAGES') === '1') {
    $kernel->addProvider(new TwigProvider(errorPages: true));
}
$app = Application::create($kernel);

$app->route()->map(['GET', 'POST'], '/boom', function (): never {
    throw new RuntimeException('SQLSTATE broken');
});
$app->route()->get('/warning', function () {
    $data = [];
    return ['value' => $data['missing']];
});

$app->route()->get('/deprecation', function () {
    trigger_error('old API in use', E_USER_DEPRECATED);
    return ['ok' => true];
});

$app->run();
