<?php

/**
 * Front controller of the PHP built-in server that FormBodyTest starts. It is a real Touch application, so the
 * request goes through the same factory as in production.
 */

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UploadedFileInterface;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\Request;
use Touch\Http\Response;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$app = Application::create(new Kernel(dirname(__DIR__)));

$describe = function (Request $request): array {
    $files = [];
    /** @var array<string, UploadedFileInterface> $uploaded */
    $uploaded = $request->getUploadedFiles();
    foreach ($uploaded as $field => $file) {
        $files[$field] = [
            'name' => $file->getClientFilename(),
            'size' => $file->getSize(),
            'content' => (string) $file->getStream(),
        ];
    }

    return ['method' => $request->getMethod(), 'body' => $request->body(), 'files' => $files];
};

// Moves the "upload" file to the path in ?to= and answers with what ends up there.
$move = function (Request $request): ResponseInterface {
    /** @var UploadedFileInterface $file */
    $file = $request->getUploadedFiles()['upload'];
    $target = (string) $request->query('to');
    $file->moveTo($target);

    return Response::json(['moved' => true, 'content' => file_get_contents($target)]);
};

foreach (['post', 'put', 'patch'] as $method) {
    $app->route()->{$method}('/echo', $describe);
    $app->route()->{$method}('/move', $move);
}

$app->run();
