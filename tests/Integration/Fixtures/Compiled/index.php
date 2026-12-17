<?php

/**
 * Front controller of the PHP built-in server that CompiledContainerTest starts: a real Touch application with the
 * compiled container turned on, in the directory of the TOUCH_COMPILED_DIR environment variable. The server starts
 * every request without classes loaded, as in production, so the first request writes the compiled container and the
 * next ones load it.
 */

use Touch\Application;
use Touch\Core\Kernel;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$kernel = new Kernel(dirname(__DIR__));
$kernel->getBuilder()->enableCompilation((string) getenv('TOUCH_COMPILED_DIR'));
$app = Application::create($kernel);

$app->route()->get('/info', fn(): array => [
    'container' => $app->getContainer()::class,
    'path' => $app->getContainer()->get('path'),
    'env' => $app->config('env'),
]);

$app->run();
