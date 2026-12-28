<?php

/**
 * Front controller of the PHP built-in server that SessionServerTest starts: a real Touch application with the
 * sessions plugin. The sessions are saved in the directory of the TOUCH_SESSION_DIR environment variable, and
 * TOUCH_SESSION_OPTIONS has the options of the provider as JSON. With TOUCH_SESSION_TWIG (`before` or `after`, the
 * order of the two providers) it has the Twig plugin too, and with TOUCH_SESSION_ERROR_PAGES as well Twig draws the
 * errors with the page of csrf-error-views, which uses the CSRF functions. With TOUCH_SESSION_CLOCKWORK (`before` or
 * `after`, the order of Clockwork's provider and the sessions one) it has the Clockwork plugin with debug on, and
 * saves what it records in the directory of TOUCH_SESSION_CLOCKWORK_DIR. With TOUCH_SESSION_REPORTS (a file) it
 * listens to SessionReporter and appends each report to that file, a JSON line each. A request with the
 * X-Test-Write-Fails header opens its session but cannot write it. With TOUCH_SESSION_TRUSTED_PROXY the application
 * trusts the proxy that the test is (127.0.0.1).
 *
 * With `persistence.cache` in the options the pool is the `sessions` service: a FilesystemAdapter in the `cache`
 * directory of TOUCH_SESSION_DIR. If that directory ends in `/missing`, it is a pool that can neither read nor write.
 */

use Mezzio\Flash\FlashMessagesInterface;
use Mezzio\Session\SessionInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\Request;
use Touch\Http\Response;
use Touch\Plugin\Clockwork\ClockworkProvider;
use Touch\Plugin\Session\CsrfMiddleware;
use Touch\Plugin\Session\CsrfToken;
use Touch\Plugin\Session\FormMiddleware;
use Touch\Plugin\Session\PreviousForm;
use Touch\Plugin\Session\SessionProvider;
use Touch\Plugin\Session\SessionReport;
use Touch\Plugin\Session\SessionReporter;
use Touch\Plugin\Twig\EngineTemplate;
use Touch\Plugin\Twig\TwigProvider;
use Touch\Tests\Plugin\Fixtures\Session\SpyPool;

use function DI\factory;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

// The built-in server has no TLS: this header lets a test pose as an https request.
if (isset($_SERVER['HTTP_X_TEST_HTTPS'])) {
    $_SERVER['HTTPS'] = 'on';
}
ini_set('session.save_path', (string) getenv('TOUCH_SESSION_DIR'));
if (isset($_SERVER['HTTP_X_TEST_WRITE_FAILS'])) {
    session_set_save_handler(new class extends SessionHandler {
        public function write(string $id, string $data): bool
        {
            return false;
        }
    });
}

$errorPages = (string) getenv('TOUCH_SESSION_ERROR_PAGES') !== '';
$clockwork = (string) getenv('TOUCH_SESSION_CLOCKWORK');
$config = $clockwork !== '' ? '/testing-debug.yml' : '/production.yml';
if ((string) getenv('TOUCH_SESSION_TRUSTED_PROXY') !== '') {
    $config = '/trusted-proxy.yml';
}
$kernel = new Kernel(dirname(__DIR__) . ($errorPages ? '/csrf-error-pages.yml' : $config));
$options = json_decode((string) getenv('TOUCH_SESSION_OPTIONS') ?: '[]', true, flags: JSON_THROW_ON_ERROR);
$providers = [new SessionProvider($options)];
$twig = (string) getenv('TOUCH_SESSION_TWIG');
if ($twig !== '') {
    $twigProvider = new TwigProvider(errorPages: $errorPages);
    $providers = $twig === 'before' ? [$twigProvider, ...$providers] : [...$providers, $twigProvider];
}
if ($clockwork !== '') {
    $clockworkProvider = new ClockworkProvider([
        'storage_files_path' => (string) getenv('TOUCH_SESSION_CLOCKWORK_DIR'),
        // No random cleanup of old requests: it must never delete what the test reads.
        'storage_expiration' => false,
    ]);
    $providers = $clockwork === 'before' ? [$clockworkProvider, ...$providers] : [...$providers, $clockworkProvider];
}
$kernel->addProvider(...$providers);
$kernel->getBuilder()->addDefinitions(['sessions' => factory(function () {
    $directory = (string) getenv('TOUCH_SESSION_DIR');
    if (str_ends_with($directory, '/missing')) {
        $pool = new SpyPool();
        $pool->getThrows = true;
        $pool->saveFails = true;
        return $pool;
    }
    $pool = new FilesystemAdapter(directory: "{$directory}/cache");
    if (isset($_SERVER['HTTP_X_TEST_WRITE_FAILS'])) {
        $pool = new SpyPool($pool);
        $pool->saveFails = true;
    }
    return $pool;
})]);
$app = Application::create($kernel);
$reports = (string) getenv('TOUCH_SESSION_REPORTS');
if ($reports !== '') {
    $app->getContainer()->get(SessionReporter::class)->listen(function (SessionReport $report) use ($reports): void {
        file_put_contents($reports, json_encode($report, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
    });
}

$session = fn(Request $request): SessionInterface => $request->getAttribute(SessionInterface::class);
$flash = fn(Request $request): FlashMessagesInterface => $request->getAttribute(FlashMessagesInterface::class);

$app->route()->get('/visits', function (Request $request) use ($session) {
    $visits = $session($request)->get('visits', 0) + 1;
    $session($request)->set('visits', $visits);
    return ['visits' => $visits];
});
$app->route()->get('/plain', fn() => ['status' => session_status()]);
$app->route()->get('/me', fn(Request $request) => ['user' => $session($request)->get('user')]);
$app->route()->post('/login', function (Request $request) use ($session) {
    $session($request)->regenerate();
    $session($request)->set('user', 'erick');
    return ['ok' => true];
});
$app->route()->post('/sign-in', function (Request $request) use ($session, $flash) {
    $session($request)->regenerate();
    $session($request)->set('user_id', 7);
    $flash($request)->flash('notice', 'Welcome');
    return ['ok' => true];
});
$app->route()->post('/secrets', function (Request $request) use ($session, $flash) {
    $session($request)->set('user', ['name' => 'ana', 'Password' => 'hunter2']);
    $session($request)->set('passphrase', 'correct-horse');
    $flash($request)->flash('new_password', 'swordfish');
    return ['ok' => true];
});
$app->route()->get('/write-then-throw', function (Request $request) use ($session, $flash) {
    $session($request)->set('user', 'other');
    $flash($request)->flash('notice', 'Never read');
    throw new RuntimeException('The route failed');
});
$app->route()->post('/logout', function (Request $request) use ($session) {
    $session($request)->clear();
    $session($request)->regenerate();
    return ['ok' => true];
});
$app->route()->post('/clear', function (Request $request) use ($session) {
    $session($request)->clear();
    return ['ok' => true];
});
$app->route()->post('/flash', function (Request $request) use ($flash) {
    $flash($request)->flash('notice', 'Saved');
    return Response::redirect('/flash', 303);
});
$app->route()->get('/flash', fn(Request $request) => ['notice' => $flash($request)->getFlash('notice')]);
$app->route()->get('/cached', function (Request $request) use ($session) {
    $session($request)->get('user');
    return Response::json([])->withHeader('Cache-Control', 'public, max-age=60');
});
$app->route()->get('/echo-then-write', function (Request $request) use ($session) {
    echo 'early';
    $session($request)->set('user', 'erick');
    return [];
});
$app->route()->get('/echo-then-read', function (Request $request) use ($session) {
    echo 'early';
    return ['user' => $session($request)->get('user')];
});
$app->route()->get('/read-echo-write', function (Request $request) use ($session) {
    $session($request)->get('user');
    echo 'early';
    $session($request)->set('user', 'other');
    return [];
});
$token = fn(Request $request): CsrfToken => $request->getAttribute(CsrfToken::class);

$app->route()->get('/form', fn(Request $request) => Response::html($token($request)->field()));
$app->route()->get('/twig-form', fn() => $app->getContainer()->get(EngineTemplate::class)->render('csrf'));
$app->route()->map(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], '/protected', fn() => ['ok' => true])
    ->lazyMiddleware(CsrfMiddleware::class);
$app->route()->post('/protected-login', function (Request $request) use ($session) {
    $session($request)->regenerate();
    return ['ok' => true];
})->lazyMiddleware(CsrfMiddleware::class);
// As /protected-login, with something in the session: an empty one is not kept in the cache.
$app->route()->post('/protected-sign-in', function (Request $request) use ($session) {
    $session($request)->regenerate();
    $session($request)->set('user', 'erick');
    return ['ok' => true];
})->lazyMiddleware(CsrfMiddleware::class);
$app->route()->post('/login-page', function (Request $request) use ($session, $token) {
    $session($request)->regenerate();
    return Response::html($token($request)->field());
})->lazyMiddleware(CsrfMiddleware::class);
$app->route()->get('/register', function (Request $request) use ($flash) {
    $form = $request->getAttribute(PreviousForm::class);
    return [
        'errors' => $form->errors(),
        'name' => $form->old('name'),
        'email' => $form->old('email'),
        'password' => $form->old('password'),
        'flashes' => $flash($request)->getFlashes(),
    ];
});
$app->route()->post('/register', function (Request $request) use ($flash) {
    if ($request->body('notice') !== null) {
        $flash($request)->flash('notice', $request->body('notice'));
    }
    $request->validate(['email' => ['required', 'email'], 'password' => ['required']]);
    return Response::redirect('/welcome', 303);
})->lazyMiddleware(FormMiddleware::class);
$app->route()->get('/twig-register', fn() => $app->getContainer()->get(EngineTemplate::class)->render('register'));
$app->route()->post('/twig-register', function (Request $request) {
    $request->validate(['email' => ['required', 'email']]);
    return Response::redirect('/welcome', 303);
})->lazyMiddleware(FormMiddleware::class);
$app->route()->post('/quiet', fn() => ['status' => session_status()])->lazyMiddleware(FormMiddleware::class);
$app->route()->get('/echo-only', function () {
    echo 'early';
    return [];
});

// Two requests in the same process, as in a long-running server: nothing of the first one may reach the second.
if (($_SERVER['REQUEST_URI'] ?? '') === '/two-requests') {
    $app->handle(new Request('POST', '/login'));
    $body = (string) $app->handle(new Request('GET', '/me'))->getBody();
    echo json_encode(['second' => json_decode($body, true), 'strict' => ini_get('session.use_strict_mode')]);
    return;
}

// A request that uses the session and then one that does not, in the same process. Clockwork has one request per
// process: it saves the second over the first, and only the first response gets its id, which this one answers with.
if (($_SERVER['REQUEST_URI'] ?? '') === '/login-then-plain') {
    $id = $app->handle(new Request('POST', '/sign-in'))->getHeaderLine('X-Clockwork-Id');
    $app->handle(new Request('GET', '/plain'));
    echo $id;
    return;
}

// A request that fails with the session open: what it leaves to the next one of the same process.
if (($_SERVER['REQUEST_URI'] ?? '') === '/failed-request') {
    $app->handle(new Request('GET', '/read-echo-write', ['Cookie' => $_SERVER['HTTP_COOKIE'] ?? '']));
    echo ' status=', session_status(), ' data=', json_encode($_SESSION);
    return;
}

$app->run();
