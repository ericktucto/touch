<?php

/**
 * Front controller of the PHP built-in servers that ResponseEmitterTest starts: a real Touch application with one
 * route for each thing the emitter has to get right.
 */

use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use GuzzleHttp\Psr7\Utils;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\Request;
use Touch\Http\Response;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$app = Application::create(new Kernel(dirname(__DIR__)));
$route = $app->route();

// A route that prints something by mistake (an echo, a dump()) before it returns.
$dump = function (): void {
    echo 'DUMP ';
};

$route->get('/json', fn(): array => ['ok' => true]);

$route->get('/cookies', function (): GuzzleResponse {
    setcookie('from_php', 'one');
    return Response::json(['ok' => true])
        ->withAddedHeader('Set-Cookie', 'from_response_a=two')
        ->withAddedHeader('Set-Cookie', 'from_response_b=three');
});

$route->get('/headers', function (): GuzzleResponse {
    header('X-Foo: php');
    return Response::json(['ok' => true])
        ->withHeader('X-Foo', 'response')
        ->withHeader('X-Multi', ['one', 'two']);
});

foreach ([204, 304] as $status) {
    $route->get("/status/{$status}", fn(): GuzzleResponse => new GuzzleResponse($status, [], 'ignored'));
}
$route->get('/status/299', fn(): GuzzleResponse => new GuzzleResponse(299, [], 'body', '1.1', 'Custom'));
$route->get('/redirect', fn(): GuzzleResponse => new GuzzleResponse(301, ['Location' => '/json']));
$route->get('/accepted', fn(): GuzzleResponse => new GuzzleResponse(202, ['Location' => '/json']));

$route->get('/dump', function () use ($dump): array {
    $dump();
    return ['ok' => true];
});

$route->get('/dump-with-length', function () use ($dump): GuzzleResponse {
    $dump();
    return Response::json(['ok' => true])->withHeader('Content-Length', '11');
});

$route->get('/gzip', function (): array {
    ob_start('ob_gzhandler');
    return ['ok' => true];
});

// Streams the file in ?path= without reading it.
$route->get('/file', function (Request $request): GuzzleResponse {
    $handle = fopen((string) $request->query('path'), 'rb');
    return new GuzzleResponse(200, ['Content-Type' => 'application/octet-stream'], Utils::streamFor($handle));
});

$route->get('/download', fn(Request $request): GuzzleResponse => Response::download(
    (string) $request->query('path'),
    'report ñ.bin',
));
$route->get('/no-content', fn(): GuzzleResponse => Response::noContent());
$route->get('/created', fn(): GuzzleResponse => Response::created(null, '/json'));

// A body that says in the log of the server that it was read.
$route->get('/tracked', fn(): GuzzleResponse => new GuzzleResponse(
    200,
    ['Content-Type' => 'text/plain'],
    new PumpStream(function (): false {
        error_log('The body was read');
        return false;
    }),
));

// A body whose size is not known.
$route->get('/unknown-size', function (): GuzzleResponse {
    $parts = ['one ', 'two ', 'three'];
    return new GuzzleResponse(
        200,
        ['Content-Type' => 'text/plain'],
        new PumpStream(function () use (&$parts): string|false {
            return array_shift($parts) ?? false;
        }),
    );
});

// A body that cannot be rewound and that reports a size of 0, like the output of a command.
$route->get('/pipe', function (): GuzzleResponse {
    $command = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('echo "hello world";');
    return new GuzzleResponse(200, ['Content-Type' => 'text/plain'], Utils::streamFor(popen($command, 'r')));
});

$app->run();
