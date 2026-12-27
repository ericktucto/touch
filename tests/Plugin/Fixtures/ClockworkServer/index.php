<?php

/**
 * Front controller of the PHP built-in server that ClockworkPasswordsTest starts: a real Touch application with the
 * Clockwork plugin and debug on, which saves what it records in the directory of the TOUCH_CLOCKWORK_DIR environment
 * variable.
 */

use Touch\Application;
use Touch\Core\Kernel;
use Touch\Plugin\Clockwork\ClockworkProvider;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$kernel = new Kernel(dirname(__DIR__) . '/testing-debug.yml');
$kernel->addProvider(new ClockworkProvider([
    'storage_files_path' => (string) getenv('TOUCH_CLOCKWORK_DIR'),
    // No random cleanup of old requests: it must never delete what the test reads.
    'storage_expiration' => false,
]));
$app = Application::create($kernel);

$app->route()->map(['POST', 'PUT'], '/login', fn() => ['ok' => true]);

$app->run();
