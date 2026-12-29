# Touch
API-first PHP microframework. The core gives you a container, the configuration, a router and JSON errors; HTML
templates and error pages, sessions, a database ORM and debugging tools are optional [plugins](#plugins).

## Table of contents

  - [Install with Composer](#install-with-composer)
  - [Steps to create basic application](#steps-to-create-basic-application)
    - [1. Create config.yml](#1-create-configyml)
    - [2. Create the application](#2-create-the-application)
    - [3. Optional config keys](#3-optional-config-keys)
    - [Environment variables](#environment-variables)
    - [Trusted proxies](#trusted-proxies)
  - [Errors](#errors)
  - [Packages](#packages)
  - [Service providers](#service-providers)
  - [Compiled container](#compiled-container)
  - [Plugins](#plugins)
    - [Whoops](#whoops)
    - [Twig](#twig)
    - [Eloquent](#eloquent)
    - [Clockwork](#clockwork)
    - [Sessions](#sessions)
    - [Monolog](#monolog)
  - [Ecosystem](#ecosystem)
    - [Routing](#routing)
    - [Middleware](#middleware)
    - [CORS](#cors)
    - [Rate limiting](#rate-limiting)
  - [Public API and versioning](#public-api-and-versioning)
  - [Upgrading from v1.0.5-alpha](#upgrading-from-v105-alpha)
  - [Upgrading from v1.0.4-alpha](#upgrading-from-v104-alpha)
  - [Upgrading from v1.0.3-alpha](#upgrading-from-v103-alpha)

## Install with Composer
```bash
composer require ericktucto/touch
```

## Steps to create basic application

### 1. Create `config.yml`

```yml
env: local # required: local, testing or production
```

`env` is required and must be one of `local`, `testing` or `production`; any other value (or a missing key)
throws `Touch\Exceptions\InvalidConfigException`, and a config file that does not exist throws
`Touch\Exceptions\ConfigNotFoundException`. Error details and the optional Whoops and Clockwork plugins depend on the
`debug` key instead, see [Errors](#errors) and [Plugins](#plugins).

### 2. Create the application

Create it in `bootstrap/app.php`, which returns it:

```php
<?php
// bootstrap/app.php
require_once dirname(__DIR__) . '/vendor/autoload.php';

use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\Response;

$kernel = new Kernel(dirname(__DIR__));
// $kernel->addProvider(...); see "Plugins"
$app = Application::create($kernel);

$app->route()->get("/", fn() => Response::json(["message" => "Hello world!!!"]));

return $app;
```

The front controller, `public/index.php`, only runs it:

```php
<?php
(require dirname(__DIR__) . '/bootstrap/app.php')->run();
```

Kept apart, other tools (a console, tests) can load the same application without serving a request.

The `Kernel` argument is the directory that contains `config.yml` (or the path of the config file itself).

### 3. Optional config keys

See [config.example.yml](config.example.yml) for a full example.

```yml
debug: false # optional: true or false. Default: true only with env: local. Never true in production
views: "./views" # Twig plugin: templates directory (default: views, relative to the config.yml directory)
definitions: # PHP files that return PHP-DI definitions, relative to the config.yml directory
  - ./definitions.php # they override the definitions of the providers
trusted_proxies: 10.0.0.0/8 # optional: proxies whose X-Forwarded-* headers count, see "Trusted proxies"
# logging: Monolog plugin (MonologProvider), see the Monolog section below
logging:
  path: ./var/app.log
# databases: Eloquent plugin (EloquentProvider), see the Eloquent section below
databases:
  default: mysql # optional: connection used by default (first one if omitted)
  mysql:
    driver: mysql
    host: localhost
    dbname: application
    user: root
    password:
  local:
    driver: sqlite
    path: ./database.sqlite
```

`debug` must be a boolean (`true` or `false`), otherwise `InvalidConfigException` is thrown. When omitted it is `true`
only with `env: local`. Never set it to `true` in production: it exposes exception details to clients.

### Environment variables
Any text value of the config can read environment variables, so that secrets stay out of the file and each
environment (Docker, a cloud) is configured without touching it. The syntax is the one of Docker Compose:

```yml
env: ${APP_ENV:-production}
debug: ${APP_DEBUG:-false}
databases:
  mysql:
    driver: mysql
    host: ${DB_HOST:-localhost}
    password: ${DB_PASSWORD} # required
```

- `${NAME}` is the value of the variable. If it is not set, `Application::create()` throws `InvalidConfigException`
  with the name of the variable and the config key. A variable that is set but empty gives an empty text.
- `${NAME:-default}` uses `default` when the variable is not set or is empty. A default cannot hold `{` or `}`.
- References work anywhere in a value, also in the middle of a text and in lists, but not in the names of the keys.
- `$${NAME}` is the literal text `${NAME}`. Any other `$` is left as it is (`pa$$word` does not change), but a `${`
  that is not one of these forms, such as a typo, throws `InvalidConfigException`.
- In YAML, quote a value inside `[...]` or `{...}`, and one whose default has `: ` or ` #`.

The variables are read from `$_ENV`, then `$_SERVER` and then `getenv()`. The names of the request are the exception:
under FPM the web server puts what it knows of each request among the variables, and the client controls much of it.
These are only read from the real environment of the process, never from `$_ENV` or `$_SERVER`:

- those that start with `HTTP_` (the headers), `PHP_AUTH_` or `SSL_CLIENT_`;
- the CGI and web server variables, such as `QUERY_STRING`, `REQUEST_URI`, `SCRIPT_NAME`, `CONTENT_TYPE`,
  `REMOTE_ADDR`, `SERVER_NAME` or `HTTPS` ([the full list](src/Core/Factories/EnvInterpolator.php));
- any of the above after `REDIRECT_` or `ORIG_`, which Apache and PHP add, such as `REDIRECT_QUERY_STRING`.

Names of your application that only look alike, such as `REDIRECT_URI` or `REQUEST_TIMEOUT`, are read as any other.

A value is always text, so a password such as `123456` is not turned into a number. `debug` also accepts `"true"` and
`"false"`, in any case, and so do the boolean options of a database connection (`strict`, `foreign_key_constraints`,
`sticky`...). That is so however they are written, which is a change from 1.7: a quoted `debug: "true"` was rejected,
and a quoted `strict: "false"` counted as true. The variables are read every time the application is created, also with
a [compiled container](#compiled-container): a variable that changes needs no new file.

Touch does not load `.env` files. In production the variables are set by the environment (Docker, systemd, your
hosting), and a `.env` file on a server is a common way to leak secrets, for instance from the public directory or a
Docker image. For development, load one before creating the application, with
[symfony/dotenv](https://symfony.com/doc/current/components/dotenv.html):

```php
// composer require symfony/dotenv
$file = dirname(__DIR__) . '/.env';
is_file($file) && (new Symfony\Component\Dotenv\Dotenv())->loadEnv($file, defaultEnv: 'local');
```

or with [vlucas/phpdotenv](https://github.com/vlucas/phpdotenv), which does nothing if there is no file:

```php
// composer require vlucas/phpdotenv
Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
```

`loadEnv()` of Symfony also sets `APP_ENV` when it is missing, to `dev` unless you give a `defaultEnv`, and `dev` is
not an `env` that Touch accepts. Neither replaces a variable that the environment already has.

### Trusted proxies
Behind a load balancer or a reverse proxy, PHP sees the connection with the proxy: its scheme is often `http`, its
host and port can be internal ones and the address is the one of the proxy. The proxy tells what the client used in the
`X-Forwarded-*` headers, but any client can send them too, so Touch ignores them unless you say which proxies to trust:

```yml
trusted_proxies: 127.0.0.1 # nginx on the same machine, proxying to PHP over HTTP
# trusted_proxies: [10.0.0.0/8, 2001:db8::/32] # a private network: IPs and CIDR ranges, IPv4 and IPv6
# trusted_proxies: '*' # who connects, whatever its IP: Heroku, Cloud Run...
# trusted_proxies: ${TRUSTED_PROXIES:-} # from a variable, separated by commas; empty trusts nobody
```

A value that is none of these throws `InvalidConfigException` when the application is created. When a trusted proxy
makes the request:

- The URI of the request has the scheme of `X-Forwarded-Proto`, the host of `X-Forwarded-Host` and the port of
  `X-Forwarded-Port`, and the `Host` header follows it. Without `X-Forwarded-Port`, the port is the one of
  `X-Forwarded-Host` or, without that header, of the `Host` header that PHP saw; if the one used names none, it is the
  default of the scheme. So `cookie_secure: 'auto'` of the [sessions](#sessions), the absolute URLs and the routes with
  `setScheme()`, `setHost()` or `setPort()` see what the client used.
- `$request->clientIp()` is the first address of `X-Forwarded-For`, from the right, that is not of a trusted proxy (the
  leftmost one if all are). What is to its left could be written by the client. An entry that is not an IP ends the
  search there: the address is then the last trusted proxy read before it, or `REMOTE_ADDR`.
- `REMOTE_ADDR` in the server params does not change: it is what PHP saw.

An IPv4 inside an IPv6 (`::ffff:127.0.0.1`, as a dual stack server gives it) counts as the IPv4, and `clientIp()` gives
it as one.

As Symfony does, Touch reads the first value of `Proto`, `Host` and `Port` when a chain of proxies sends several, and
takes a value only if it is valid (`http` or `https`, a host with an optional port, a port from 1 to 65535): otherwise
the request keeps what PHP saw. `Forwarded` (RFC 7239) is not read.

**Your proxy must set or remove the four headers**, not pass on the ones of the client, or a client chooses them. In
nginx:

```nginx
proxy_set_header Host $host;
proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
proxy_set_header X-Forwarded-Proto $scheme;
proxy_set_header X-Forwarded-Host $host;
proxy_set_header X-Forwarded-Port $server_port;
```

**Use `'*'` only if the application cannot be reached without going through the proxy.** Otherwise anyone who connects
to it can pose as any IP, host or scheme. `'*'` trusts one hop, the one that connects: with a CDN in front of the load
balancer, `clientIp()` would be the CDN, so list the ranges of both instead.

The headers are applied to the request that Touch builds for `run()`; a request that you give to `handle()` is used
as it is.

## Errors
Errors are answered as `application/problem+json` ([RFC 9457](https://www.rfc-editor.org/rfc/rfc9457)). An exception
that is not caught in a route answers a generic `500`; the exception message is never sent:

```json
{"type":"about:blank","title":"Internal Server Error","status":500}
```

With `debug` enabled the body adds an `exception` member with the class, message, file, line and trace:

```json
{
  "type": "about:blank",
  "title": "Internal Server Error",
  "status": 500,
  "exception": {
    "class": "RuntimeException",
    "message": "Something failed",
    "file": "/app/src/UserController.php",
    "line": 42,
    "trace": ["#0 /app/vendor/league/route/src/Route.php(..): ...", "#1 {main}"]
  }
}
```

HTTP exceptions from league/route (`NotFoundException`, `BadRequestException`...) and your own subclasses of
`League\Route\Http\Exception` keep their status and headers, with or without `debug`. Their message goes in `detail`
(only when it adds something to `title`, so a plain 404 has no `detail`). That message is meant for the client, so
never put internal details in it:

```php
use League\Route\Http\Exception\BadRequestException;

$app->route()->get('/users/{id}', fn() => throw new BadRequestException('Invalid id'));
// 400 Content-Type: application/problem+json
// {"type":"about:blank","title":"Bad Request","status":400,"detail":"Invalid id"}
```

The status line always carries the standard phrase (`400 Bad Request`), never the exception message. The `404` and
`405` the router generates go through the same handler. Invalid input answers `422` with an `errors` member, see
[Validation](#validation). A request that cannot be read, such as one with a control character in a header, answers
`400` and no route runs. A malformed JSON body answers `400` too, when the route reads it (see
[Request class](#request-class)).

### HTML error pages
A web application can show its errors as pages. The Twig plugin brings them ready with
`new TwigProvider(errorPages: true)`, see [Error pages](#error-pages). To draw them yourself, implement
`Touch\Http\HtmlErrorRenderer` and register it in the container, before creating the application (or in a service
provider):

```php
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Touch\Http\HtmlErrorRenderer;

class MyErrorPages implements HtmlErrorRenderer
{
    public function render(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $problem,
        Throwable $exception,
    ): ResponseInterface {
        $title = htmlspecialchars($problem['title'] ?? 'Error');
        $detail = htmlspecialchars($problem['detail'] ?? '');
        $response->getBody()->write("<!doctype html><h1>{$problem['status']} {$title}</h1><p>{$detail}</p>");

        return $response;
    }
}

$kernel = new Kernel(dirname(__DIR__));
$kernel->getBuilder()->addDefinitions([HtmlErrorRenderer::class => \DI\autowire(MyErrorPages::class)]);
$app = Application::create($kernel);
```

The page is used only when the client prefers HTML: its `Accept` header names `text/html` (or
`application/xhtml+xml`) with more weight than JSON, as a browser does. `fetch()` and curl (`*/*`), a request without
`Accept` and a tie still get `application/problem+json`, so an API in the same application does not change.

- `$response` has the status and the headers of the error (such as `Allow` on a `405`) and an empty body. Write the
  page in it and return it; `Content-Type` is `text/html; charset=utf-8` unless you set another.
- `$problem` has the members of the problem+json: `type`, `title`, `status`, `detail` (if any), `errors` (on a `422`,
  as an array) and `exception` (only on a `500` with `debug`).
- `$exception` is the original exception, also without `debug`. Use it to choose a page, but never print its
  message or trace: they are in `$problem['exception']` only on a `500` with `debug`, as in the JSON.
- Escape everything you print: the messages can hold any text, also from the client.

An error answer whose format depends on `Accept` carries `Vary: Accept`, so that caches keep both apart: every one
once a renderer is registered and, with `debug` and [Whoops](#whoops), the `500`s even without one. With both, a browser
gets the page of Whoops on a `500` instead of yours. If the renderer throws, the error is answered as
`application/problem+json` and the failure is logged.

### Logging
Every `500` is logged, with or without `debug`; `4xx` errors are not, but an [HTML error page](#html-error-pages) that
fails is, whatever the status. Touch uses the `Psr\Log\LoggerInterface` of the container if there is one, and
`error_log()` otherwise (stderr under FPM or Docker). The [Monolog](#monolog) plugin sets one up from `config.yml`.
To use your own logger, register it before creating the application (or in a service provider):

```php
use Psr\Log\LoggerInterface;

$kernel = new Kernel(dirname(__DIR__));
$kernel->getBuilder()->addDefinitions([
    LoggerInterface::class => fn() => new MyLogger(), // Monolog, etc.
]);
$app = Application::create($kernel);
```

The record is `error` level, with the message `Uncaught <class>: <message>` and the exception in
`$context['exception']`.

The default logger writes each record on one line: the line breaks of the message and of the stack trace come out as
`\n`, and the other control characters escaped, so that a client cannot forge log lines with data that ends up in
a message. A `LoggerInterface` of your own is responsible for the same.

## Packages
The core is built on:

  1. [PHP-DI][phpdi-doc] (dependency injection container)
  2. [league/route][routing-doc] (router, PSR-7 messages and PSR-15 middleware)
  3. [Guzzle PSR-7][guzzle-psr7-doc] (HTTP messages)
  4. [Valitron][valitron-doc] (request validation)

Each [plugin](#plugins) needs its own package, which is not installed with Touch:

| Plugin | Package | Purpose |
|---|---|---|
| [Whoops](#whoops) | [filp/whoops][whoops-doc] (dev) | Error pages |
| [Twig](#twig) | [twig/twig][twig-doc] | HTML templates |
| [Eloquent](#eloquent) | [illuminate/database][eloquent-doc] | Laravel's ORM |
| [Clockwork](#clockwork) | [itsgoingd/clockwork][clockwork-doc] (dev) | Debugger |
| [Sessions](#sessions) | [mezzio/mezzio-session-ext][session-doc] (or a [PSR-6 cache](#sessions-in-a-cache)) and [mezzio/mezzio-flash][flash-doc] | Sessions and flash messages |
| [Monolog](#monolog) | [monolog/monolog][monolog-doc] | Logger |

## Service providers
A service provider hooks into the kernel lifecycle. Extend `Touch\Core\Contracts\AbstractServiceProvider` and
override what you need: `register()` receives the `ContainerBuilder` (add definitions; the container does not exist
yet) and `boot()` receives the built container.

```php
<?php
use DI\ContainerBuilder;
use Psr\Container\ContainerInterface;
use Touch\Application;
use Touch\Core\Contracts\AbstractServiceProvider;
use Touch\Core\Kernel;

class MyProvider extends AbstractServiceProvider
{
    public function register(ContainerBuilder $builder): void
    {
        $builder->addDefinitions(['app.name' => 'My app']);
    }

    public function boot(ContainerInterface $container): void
    {
        // container ready: global side effects go here
    }
}

$kernel = new Kernel(dirname(__DIR__));
$kernel->addProvider(new MyProvider());
$app = Application::create($kernel);
```

Providers must be added before `Application::create()`; `register()` and `boot()` run in the order they were added.
A provider that implements `Touch\Core\Contracts\TerminableProvider` also gets `terminate($request, $response)`,
called after the response has been emitted. Touch does not close the connection first, so slow work there still
delays the end of the request.

A provider that implements `Touch\Core\Contracts\CachingProvider` says with `cacheDirectories()` which folders hold
files that can be deleted at any time, because they are made again when needed. `TwigProvider` does, with its `cache`
folder. A deploy script can empty them:

```php
<?php // clear-cache.php, in the project root
$app = require __DIR__ . '/bootstrap/app.php';

foreach ($app->getKernel()->getProviders() as $provider) {
    if (!$provider instanceof \Touch\Core\Contracts\CachingProvider) {
        continue;
    }
    foreach ($provider->cacheDirectories() as $folder) {
        $path = realpath($folder);
        // never a relative or missing folder, the whole disk or the whole project
        if (!str_starts_with($folder, '/') || !$path || !is_dir($path) || $path === '/' || $path === __DIR__) {
            echo "Skipped {$folder}\n";
            continue;
        }
        // the children come before their folder, and a link to a folder is not followed
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        echo "Emptied {$folder}\n";
    }
}
```

Everything in those folders is deleted: keep [sessions](#sessions-in-a-cache) and [rate limits](#rate-limiting) out
of them, or everyone is logged out and the limits start again.

## Compiled container
PHP-DI can compile the container into a PHP file, so that a request does not analyse the definitions again. Turn it on
through the builder before `Application::create()`, and only in production: while you develop, the file would keep
serving old definitions.

```php
$kernel = new Kernel(dirname(__DIR__));
$kernel->getBuilder()->enableCompilation(dirname(__DIR__) . '/var/cache/container');
$app = Application::create($kernel);
```

  - PHP-DI writes `CompiledContainer.php` on the first request and never regenerates it, so delete the directory on
    every deploy. Keep sessions and rate limits out of the folders you empty on deploy, or everyone is logged out
    and the limits start again.
  - The file keeps the definitions: the project path and the options you give to the providers (`TwigProvider`,
    `ClockworkProvider`, `SessionProvider`), among others. `config.yml` is still read on every request, so changing it does not need
    a new file.
  - Definitions have to be compilable. The values in them, such as the options of a provider, can hold scalars and
    arrays: an object nested in them, or a closure that uses `$this` or `use`, makes `Application::create()` throw.
    Write such a factory as a class, as the providers do:
    `factory([MyFactory::class, 'create'])->parameter('options', $options)`.
  - The files of the `definitions` config key are compiled with the other definitions, so changing them, or the list,
    also needs a new compiled file: delete the directory, as above.

See the [PHP-DI documentation on compilation][phpdi-performance].

## Plugins
Plugins live in `Touch\Plugin\*` and are service providers. Their packages are optional: when a plugin needs a
package that is not installed, its provider throws a `MissingPackageException` when the application is created, telling
you what to install.

### Whoops
Error pages. Install the package (as a dev dependency is fine) and add the provider before `Application::create()`:

```bash
composer require --dev filp/whoops
```

```php
use Touch\Plugin\Whoops\WhoopsProvider;

$kernel = new Kernel(dirname(__DIR__));
$kernel->addProvider(new WhoopsProvider());
$app = Application::create($kernel);
```

It is only activated when `debug` is `true` (by default, only with `env: local`); otherwise Whoops is never
registered and the package is not needed, so a `composer install --no-dev` deploy keeps working with the provider in
place. When active, the `Whoops\Run` instance is available in the container as `Whoops\Run::class`, so you can add
your own handlers to it. It handles the errors inside and outside the routes, so your handlers see both.

With `debug`, this is what a client gets:

| Error | Client | Response |
|---|---|---|
| `500` of a route | A browser (see [HTML error pages](#html-error-pages)) | The Whoops page |
| `500` of a route | curl, `fetch()` and other clients | problem+json with the `exception` member |
| `404`, `405`, `422` and other HTTP exceptions | Any | As without Whoops: your error page or problem+json |

Without `debug`, every error is answered as without Whoops. On a `500` with `debug`, the Whoops page takes the place of
your [HTML error page](#html-error-pages), the one of Twig included: to see your own `500` page while developing, set
`debug: false`. If Whoops cannot draw its page, the error is answered as without it and the failure is logged.

With `debug`, a PHP warning or notice is turned into an exception, so in a route it is a `500`. A deprecation is not:
PHP handles it as usual, logging it if `log_errors` is on, and the route goes on. Without `debug`, none of the three
stops the route, and PHP logs them according to its settings.

The page lists the superglobals of the request and the environment with the passwords hidden: every value whose name
contains `pass`, in any case. An array with one of those names at any level (such as `user[password]`) is hidden as a
whole. In `$_SERVER`, so are a value with such a parameter (the query string or the `Cookie` header, for instance) and a
`Basic` `Authorization` header. A `PrettyPageHandler` that you push to the `Run` replaces the one of Touch and hides
none of this.

This is not a filter of everything on the page: the exception message is shown as it is, and so are the arguments of the
stack frames, which Whoops lists when `symfony/var-dumper` is installed and PHP keeps them
(`zend.exception_ignore_args=Off`). Mark a parameter with PHP's `#[\SensitiveParameter]` attribute to leave its value
out of the trace:

```php
function login(string $user, #[\SensitiveParameter] string $password): void { /* ... */ }
```

### Twig
HTML templates. Install the package and add the provider before `Application::create()`:

```bash
composer require twig/twig
```

```php
use Touch\Plugin\Twig\TwigProvider;

$kernel = new Kernel(dirname(__DIR__));
$kernel->addProvider(new TwigProvider());
$app = Application::create($kernel);
```

Templates live in the directory set by the `views` config key (default `views`, relative to the directory of
`config.yml`, or an absolute path). `Touch\Plugin\Twig\EngineTemplate` renders `views/users/index.twig` from
`users.index` and returns a ready HTML `Response`:

```php
use Touch\Plugin\Twig\EngineTemplate;

$app->route()->get('/users', fn() => $app->getContainer()
    ->get(EngineTemplate::class)
    ->render('users.index', ['title' => 'Users']));
```

The `Twig\Environment` instance is in the container as `Twig\Environment::class`, so you can add extensions to it or
inject it. `TwigProvider` accepts the `Twig\Environment` options:

```php
$kernel->addProvider(new TwigProvider(['cache' => dirname(__DIR__) . '/var/cache/twig']));
```

Give `cache` as an absolute path: a relative one is read against the current directory, which is not the same for the
web server and for a command.

If `twig/twig` is not installed, the provider throws `MissingPackageException` when the application is created. Touch
needs Twig 3.32.1 or later, because the versions before it have known security issues: if Composer does not let you
update Touch, update both with `composer update ericktucto/touch twig/twig`.

#### URLs of routes
`path(name, params)` gives the path of a [named route](#named-routes), with the parameters that are not in its path in
the query:

```twig
<a href="{{ path('users.show', {id: user.id}) }}">{{ user.name }}</a>
{# /users/5?tab=posts #}
<a href="{{ path('users.show', {id: 5, tab: 'posts'}) }}">Posts</a>
```

Unlike `generateUrl()`, it encodes the parameters of the path, so a `/`, a `?` or a space stays inside its parameter.
The `/` are kept in a value that the pattern of the parameter matches, as with `{file:.+}`. Give it values that are not
encoded yet. A parameter of the current route that you leave out is taken from the URL of the request, as
`generateUrl()` does.

There is no `url()` for absolute URLs: they depend on the request being served, which in a process that serves many is
not the one of the container. Build it in the route and give it to the template, see
[Named routes](#named-routes).

#### Error pages
The provider can also draw the errors (`404`, `500`...) as HTML pages. It is off by default:

```php
$kernel->addProvider(new TwigProvider(errorPages: true));
```

They are used only when the client prefers HTML, as a browser does; `fetch()` and curl still get
`application/problem+json`, see [HTML error pages](#html-error-pages). The first template found draws the page:

1. `errors/<status>.twig` in your views directory, such as `errors/404.twig`.
2. `errors/error.twig`, for the statuses without their own.
3. A plain page that comes with Touch, so no template is needed.

Every template receives these variables, always defined (also with `strict_variables`):

| Variable | Content |
|---|---|
| `status` | The status code, such as `404` |
| `title` | The standard phrase, such as `Not Found`; empty if the status has none |
| `detail` | The message of an HTTP exception, or `null` |
| `errors` | On a `422`, the messages of each field; otherwise an empty array |
| `exception` | Only on a `500` with `debug`, an array with `class`, `message`, `file`, `line` and `trace`; otherwise `null` |

```twig
{# views/errors/404.twig #}
<h1>{{ status }} {{ title }}</h1>
{% if detail %}<p>{{ detail }}</p>{% endif %}
```

`detail`, `errors` and `exception` can hold any text, also from the client, so your templates must escape them. Twig
does it by default; if you turn `autoescape` off, use the `e` filter. If a template fails, the error is answered as
`application/problem+json` and the failure is logged.

### Eloquent
Database access with Eloquent ORM (versions 12 and 13). Install the package and add the provider before
`Application::create()`:

```bash
composer require illuminate/database
```

```php
use Touch\Plugin\Eloquent\EloquentProvider;

$kernel = new Kernel(dirname(__DIR__));
$kernel->addProvider(new EloquentProvider());
$app = Application::create($kernel);
```

Connections are set in the `databases` key of `config.yml`. The `default` key is optional (the first connection is
used when omitted):

```yml
databases:
  default: mysql
  mysql:
    driver: mysql
    host: localhost
    dbname: application
    user: root
    password:
  local:
    driver: sqlite
    path: ./database.sqlite
```

Supported drivers are `mysql`, `pgsql`, `sqlite` and `sqlsrv`. Touch keys `dbname`, `user` and `path` are accepted,
and so are the Laravel ones (`database`, `username`); any other option (`port`, `charset`, `prefix`...) is passed
as is. For `mysql`, `charset` defaults to `utf8mb4`. A relative sqlite path is relative to the directory of
`config.yml`, and the file must exist (create it with `touch database.sqlite`); `:memory:` is also accepted.

Values can come from [environment variables](#environment-variables). In the boolean options of Laravel (`strict`,
`sticky`, `foreign_key_constraints`...) the texts `"true"` and `"false"` are read as booleans, also when quoted in the
file.

Models are regular Eloquent models, and the connection is set when the application boots:

```php
use Illuminate\Database\Eloquent\Model;

class User extends Model
{
    protected $fillable = ['name'];
}

$app->route()->get('/users', fn() => Response::json(User::query()->get()->toArray()));
```

`Illuminate\Database\ConnectionResolverInterface::class` and `Illuminate\Database\Capsule\Manager::class` are in
the container, so you can use the query builder or the schema builder directly:

```php
use Illuminate\Database\ConnectionResolverInterface;

$db = $app->getContainer()->get(ConnectionResolverInterface::class)->connection();
$db->table('users')->where('name', 'erick')->first();
$db->getSchemaBuilder()->hasTable('users');
```

Model events (observers, `creating`...) need an event dispatcher, which is not included. Install
`composer require illuminate/events` and set it in the `boot()` of your own provider:

```php
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;

Model::setEventDispatcher(new Dispatcher());
```

If `illuminate/database` is not installed, the provider throws `MissingPackageException` when the application is
created.

### Clockwork
Debugger. Install the package (as a dev dependency is fine) and add the provider before `Application::create()`:

```bash
composer require --dev itsgoingd/clockwork
```

```php
use Touch\Plugin\Clockwork\ClockworkProvider;

$kernel = new Kernel(dirname(__DIR__));
$kernel->addProvider(new ClockworkProvider());
$app = Application::create($kernel);
```

Like Whoops, it is only activated when `debug` is `true` (by default, only with `env: local`); otherwise nothing from
Clockwork is loaded and the package is not needed, so a `composer install --no-dev` deploy keeps working with the
provider in place.

When active, open the web interface at `/clockwork` or use the Clockwork browser extension, which talks to the API at
`/__clockwork/`. It records the request, the response, the controller, and the views rendered with Twig (if
`TwigProvider` is registered) and the Eloquent queries (if `EloquentProvider` is registered). For the queries it
needs `illuminate/events`, which `illuminate/database` does not install: with `EloquentProvider` and `debug` on,
the application fails to boot until you run `composer require --dev illuminate/events`. Responses that do not reach
a controller are recorded too: 404, 405 and 500 (it uses `$app->route()->wrap()`, see [Middleware](#middleware)).
It wraps outside the other plugins, in any registration order, so it also sees what they do, such as the 500 of a
session that could not be saved.

With `SessionProvider` registered, in any order, the "Session" section of a request shows the data of your application
as it was at the end of it, and a "Session" tab shows the state of the session (with its full id), the keys that the
request added, changed or removed, the flash messages and the [forms](#forms). A route that does not use the session is
shown as not opened: Clockwork does not open it. Clockwork saves the session in its files, and the id is enough to use
it: like the rest, it only happens with `debug` on.

Before anything is saved, the value of every key containing `pass` (in any case, at any level, such as `user[Password]`)
is replaced with `*removed*` in the query (also in the URL), the form and JSON bodies, the cookies and the session data.
A body with a urlencoded `Content-Type` that PHP did not read into the post data is saved as the parsed array. Any other
body that is not JSON (plain text, XML, multipart or a form without `Content-Type`) is saved as it is, unless it
contains `pass`: then all of it is replaced. The rest is saved as it is, passwords included: the headers, such as
`Authorization` and `Cookie` (with the session id), and the values in the database queries, the models changed with
Eloquent and what you log with `clock()`.

Model events are not enabled by Clockwork: if you set your own dispatcher with `Model::setEventDispatcher()`, it is
reused to also record model actions.

Options are those of Clockwork vanilla (`vendor/itsgoingd/clockwork/Clockwork/Support/Vanilla/config.php`), merged over
`['enable' => true, 'register_helpers' => true, 'web' => ['enable' => '/clockwork', 'path' => false]]` (a shallow
merge: passing `web` replaces the whole `web` default). For example, the requests are stored by default in
`<project>/clockwork` (next to `vendor/`), which must not be reachable from the web: it holds headers and SQL. With a
`public/` document root it is not; to store them elsewhere:

```php
$kernel->addProvider(new ClockworkProvider(['storage_files_path' => dirname(__DIR__) . '/var/clockwork']));
```

The `clock()` helper is registered, for example `clock('message')` adds a log line to the current request.

Clockwork exposes the data of every request, including database queries and headers. Never enable `debug` in
production.

### Sessions
Sessions and flash messages, with [mezzio-session][session-doc] and [mezzio-flash][flash-doc], on PHP's native session
or [in a cache](#sessions-in-a-cache). For PHP's sessions, install the packages and add the provider before
`Application::create()`:

```bash
composer require mezzio/mezzio-session-ext mezzio/mezzio-flash
```

```php
use Touch\Plugin\Session\SessionProvider;

$kernel = new Kernel(dirname(__DIR__));
$kernel->addProvider(new SessionProvider());
$app = Application::create($kernel);
```

Every route receives the session and the flash messages as attributes of the request:

```php
use Mezzio\Flash\FlashMessagesInterface;
use Mezzio\Session\SessionInterface;
use Touch\Http\Request;
use Touch\Http\Response;

$app->route()->get('/cart', function (Request $request) {
    $session = $request->getAttribute(SessionInterface::class);
    $messages = $request->getAttribute(FlashMessagesInterface::class);

    return Response::json([
        'items' => $session->get('items', []),
        'notice' => $messages->getFlash('notice'),
    ]);
});
```

After a login, call `regenerate()` so that the session gets a new id, and on logout empty it and regenerate it too:

```php
$app->route()->post('/login', function (Request $request) use ($users) {
    $user = $users->authenticate($request->body('email'), $request->body('password'));
    if ($user === null) {
        return Response::redirect('/login', 303);
    }
    $session = $request->getAttribute(SessionInterface::class);
    $session->regenerate();
    $session->set('user_id', $user->id);

    return Response::redirect('/', 303);
});

$app->route()->post('/logout', function (Request $request) {
    $session = $request->getAttribute(SessionInterface::class);
    $session->clear();
    $session->regenerate();

    return Response::redirect('/', 303);
});
```

A flash message is written in one request and read in a later one, such as the page after a redirect:

```php
$app->route()->post('/profile', function (Request $request) {
    // save the profile...
    $request->getAttribute(FlashMessagesInterface::class)->flash('notice', 'Profile saved');

    return Response::redirect('/profile', 303);
});

$app->route()->get('/profile', fn(Request $request) => Response::json([
    'notice' => $request->getAttribute(FlashMessagesInterface::class)->getFlash('notice'),
]));
```

The message lasts until the next request that uses the session, whether it reads the message or not: requests that do
not touch the session, such as those of an API, do not consume it.

The session is only opened when a route uses it (or the flash messages), so the routes of an API get no cookie.
Changes are saved after the route returns, also when it ends in an error.

A response of a route that used the session gets the cache headers of `cache_limiter` (by default, `nocache`), also
when nothing changed, unless it has its own.

`SessionProvider` takes the options of Mezzio's `PhpSessionPersistence`. What you do not give comes from `php.ini`,
except these defaults of Touch:

| Option | Default | Meaning |
|---|---|---|
| `name` | `session.name` | Name of the cookie: not only digits, no spaces, `=`, `,`, `;`, `.` or `[` |
| `cookie_lifetime` | `session.cookie_lifetime` | Seconds; `0` lasts until the browser is closed |
| `cookie_path` | `session.cookie_path` | Path of the cookie, without `;` |
| `cookie_domain` | `session.cookie_domain` | Domain of the cookie, without `;` |
| `cookie_secure` | `'auto'` | `Secure` only when the request is `https`; `true` or `false` to fix it |
| `cookie_httponly` | `true` | JavaScript cannot read the cookie |
| `cookie_samesite` | `'Lax'` | `'Strict'`, `'Lax'`, `'None'` (needs `cookie_secure: true`) or `''` to not send it |
| `cache_limiter` | `session.cache_limiter` | `'nocache'`, `'private'`, `'private_no_expire'`, `'public'` or `''`: cache headers of the responses that use the session |
| `cache_expire` | `session.cache_expire` | Minutes, for the `public` and `private` cache limiters |
| `persistence.ext` | | PHP's sessions: `['non_locking' => bool, 'delete_cookie_on_empty_session' => bool]` |
| `persistence.cache.pool` | | [Sessions in a cache](#sessions-in-a-cache): id of a PSR-6 pool in the container (required there) |
| `persistence.cache.lifetime` | `session.gc_maxlifetime` | Seconds a session in the cache lasts without being used, more than `0` |

An unknown option or an invalid value throws `InvalidArgumentException` when the application is created, and so does
giving both `persistence.ext` and `persistence.cache`. The numbers are integers, 0 or more, and `cookie_httponly` and
the keys of `persistence.ext` are booleans. `'None'` needs `cookie_secure => true` (not `'auto'`) because browsers drop
a `SameSite=None` cookie without `Secure`.

If PHP cannot open or save the session (a `session.save_path` that does not exist, Redis down...), the request answers
`500`, without the session cookie, and the error is logged.

```php
$kernel->addProvider(new SessionProvider(['name' => 'app', 'cookie_secure' => true]));
```

- `cookie_secure: 'auto'` depends on the scheme of the request. Behind a proxy that terminates TLS, PHP sees `http`:
  list the proxy in [`trusted_proxies`](#trusted-proxies) (or set `cookie_secure` to `true`).
- With PHP's sessions, the plugin turns `session.use_strict_mode` on, so that PHP does not accept a session id made up
  by a client. `session.auto_start` must be off.
- `php.ini` says where PHP's sessions are saved and how long they last (`session.save_handler`, `session.save_path`,
  `session.gc_maxlifetime`).
- PHP locks its session during the request: a slow request holds back the others of the same user that use it. With
  `persistence.ext.non_locking` it is read without keeping the lock, and then two requests can overwrite each other's
  changes.
- Do not print anything (`echo`, `dump()`...) before using the session. Without `output_buffering`, PHP cannot open its
  session once output has started, so Touch throws a `LogicException` with the file and line where it started.

If a package is missing, the provider throws `MissingPackageException` when the application is created.

#### Sessions in a cache
With `persistence.cache`, the sessions are kept in a [PSR-6][psr6] cache pool instead of in PHP's sessions. Everything
above works the same: flash messages, CSRF, forms and Clockwork. It needs `mezzio-session` and an implementation of
PSR-6, such as [Symfony Cache][symfony-cache], but not `mezzio-session-ext`:

```bash
composer require mezzio/mezzio-session mezzio/mezzio-flash symfony/cache
```

The pool is a service of the container, so you configure it as any other, for example in a file of the
[`definitions`](#3-optional-config-keys) config key (or in the `register()` of a [provider](#service-providers)):

```php
<?php
// definitions.php, next to config.yml
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

use function DI\create;

return [
    // or a RedisAdapter, a PdoAdapter...
    'sessions.pool' => create(FilesystemAdapter::class)->constructor('sessions', 0, __DIR__ . '/var/sessions'),
];
```

```php
$kernel->addProvider(new SessionProvider(['persistence' => ['cache' => [
    'pool' => 'sessions.pool',
    'lifetime' => 7200,
]]]));
```

The cookie and cache header options are the same, with the same defaults. What changes:

- **No locking.** Two requests of the same session at the same time can overwrite each other's changes, as with
  `non_locking`. A request that ends after a logout of the same session does not save it again, which makes it less
  likely to bring it back, but not impossible: PSR-6 cannot close the gap between reading and saving.
- **A write per request.** A session lasts `lifetime` seconds since it was last used, and PSR-6 cannot extend that
  without writing, so each request that uses the session saves it, even when it did not change.
- **Use a pool of its own**: `clear()` on a cache shared with the rest of the application would end every session.
- **No PHP sessions nor `$_SESSION`.** It calls no `session_*()` function, so it also works in a process that serves
  many requests (RoadRunner, Swoole, FrankenPHP's worker mode). `session.auto_start` still has to be off: PHP would open
  a session of its own on every request.
- **Only its own ids.** A cookie that is not 32 hexadecimal characters, or whose id is not in the pool, is as no
  cookie, and the first write makes a new id. After that it only changes with `regenerate()`. The keys in the pool are
  `touch.session.` and a hash of the id, so the ids do not end up in the logs of the pool.
- **An empty session is not kept**: it is deleted from the pool and its cookie is sent expired.
- **Failures.** If the pool throws, or does not save or delete, the request answers `500` without the session cookie
  and the error is logged.
- **Output printed before the response** (`echo`, `dump()`...) does not stop the session from being saved. Without
  `output_buffering`, though, PHP cannot send the headers then, and Touch logs it. A new cookie never reaches the
  client: after a `regenerate()`, such as a login, the old session is already deleted, so the user ends up logged out.

**What the pool does not report cannot be detected.** Symfony Cache, for one, catches the errors of a read (Redis down,
say) and returns a miss: the request answers as usual with an empty session, as if the user had logged out (and a
`CsrfMiddleware` answers `403`). Its failed writes and deletes are reported, so a request that saves the session answers
`500`. It only logs those errors to the logger given to the pool with `setLogger()`: give it one, or a read that fails
leaves no trace.

#### CSRF protection
Put `CsrfMiddleware` on the routes or groups with forms. Every request that is not `GET`, `HEAD`, `OPTIONS` or `TRACE`
then needs the token of the session, or it answers `403` (as a page or problem+json, see [Errors](#errors)):

```php
use League\Route\RouteGroup;
use Touch\Plugin\Session\CsrfMiddleware;

$app->route()->group('/account', function (RouteGroup $group) {
    $group->get('/profile', [ProfileController::class, 'edit']);
    $group->post('/profile', [ProfileController::class, 'update']);
}, CsrfMiddleware::class);
```

It is not global on purpose: an API without sessions does not need it. Remember the forms outside the group, such as
login and logout.

With `TwigProvider`, the templates have `csrf_field()`, the hidden input, and `csrf_token()`, its value:

```twig
<form method="post" action="/account/profile">
    {{ csrf_field() }}
    <button>Save</button>
</form>
```

Without Twig, the token is an attribute of the request:

```php
use Touch\Plugin\Session\CsrfToken;

$app->route()->get('/form', fn(Request $request) => Response::html(
    '<form method="post">' . $request->getAttribute(CsrfToken::class)->field() . '<button>Send</button></form>',
));
```

The token is read from the `X-CSRF-Token` header, for `fetch()`, or else from the `_token` field of a form. With Twig,
put it in the page with `csrf_token()`:

```html
<meta name="csrf-token" content="{{ csrf_token() }}">
<script>
    fetch('/account/profile', {
        method: 'DELETE',
        headers: {'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content},
    });
</script>
```

Without Twig, write the same `<meta>` with the value of the request's token:

```php
use Touch\Plugin\Session\CsrfToken;

$token = htmlspecialchars($request->getAttribute(CsrfToken::class)->value());
$meta = "<meta name=\"csrf-token\" content=\"{$token}\">";
```

There is one token per session, so several forms and tabs share it. It changes when the session is regenerated, on a
login or a logout: the old one is no longer valid, and a page drawn by that same request already has the new one.

`csrf_token()` and `csrf_field()` use the session like any other code, so a layout that has them starts a session on
every page it draws, a `404` included. Where there is no token of a request, as on the error page of a session that
could not be saved, they give an empty string, so the page is still drawn. If PHP cannot open the session, nothing
that uses it can be drawn: an error page with them falls back to problem+json, and the error is logged.

#### Forms
When a form is not valid, `FormMiddleware` takes the browser back to it with the errors of each field and the values
it sent, so the page can show them. Put it on the routes or groups that receive forms, with `CsrfMiddleware`:

```php
use Touch\Plugin\Session\CsrfMiddleware;
use Touch\Plugin\Session\FormMiddleware;
use Touch\Plugin\Twig\EngineTemplate;

$app->route()->get('/register', fn() => $app->getContainer()->get(EngineTemplate::class)->render('register'));
$app->route()->post('/register', function (Request $request) use ($users) {
    $users->create($request->validate([
        'name' => ['required'],
        'email' => ['required', 'email'],
        'password' => ['required', ['lengthMin', 12]],
    ]));

    return Response::redirect('/', 303);
})->lazyMiddlewares([CsrfMiddleware::class, FormMiddleware::class]);
```

When `validate()` fails, or the route throws a `ValidationException` itself, `FormMiddleware` answers `303` to the same
URL and keeps the errors and the values for the next request. Only a browser gets that: the request has to prefer
HTML (see [Errors](#errors)) and not be `GET`, `HEAD`, `OPTIONS` or `TRACE`. A `fetch()` that asks for JSON, a client
of the API and a form sent by `GET` (a search) still get the `422` as problem+json.

With `TwigProvider`, the form reads them with `old()` and `errors()`:

```twig
<form method="post" action="/register">
    {{ csrf_field() }}
    <input name="name" value="{{ old('name') }}">
    {% for message in errors('name') %}<p class="error">{{ message }}</p>{% endfor %}
    <input name="email" value="{{ old('email') }}">
    {% for message in errors('email') %}<p class="error">{{ message }}</p>{% endfor %}
    <input type="password" name="password">
    {% for message in errors('password') %}<p class="error">{{ message }}</p>{% endfor %}
    <button>Sign up</button>
</form>
```

`old()` takes a default for the first time the form is shown (`old('email', user.email)`), and `errors()` without a
field gives all of them by field. Without Twig they are in the `PreviousForm` attribute of the request. Escape what
`old()` returns, because the client sent it (Twig does it for you):

```php
use Touch\Plugin\Session\PreviousForm;

$form = $request->getAttribute(PreviousForm::class);
$name = htmlspecialchars((string) $form->old('name', ''));
$errors = $form->errors('name'); // the messages of the field, or []
```

  - Nested fields are asked for with a dot: `old('address.city')` and `errors('address.city')` are the field
    `name="address[city]"`. PHP turns the dots of a field name into `_`, so do not name a field `address.city`.
  - `_token` and every field with `password` in its name, at any level, are never kept, so a password has to be typed
    again. Add others, such as `pin` or `cvv`, with `new FormMiddleware(except: ['pin', 'cvv'])`. Files are not kept
    either.
  - When the form is shown at another URL, such as `GET /users/create` for `POST /users`, give its path:
    `new FormMiddleware('/users/create')`. It has to be a local path, and the query of the `POST` is not kept. An
    instance goes in `->middleware()` of the route, or in the third parameter of `group()`.
  - The errors and the values are flash messages of their own, not in `getFlashes()`: they last until the next request
    that uses the session, which is the form after the redirect, unless another request that uses the session (an
    image or a `fetch()` served by PHP) comes first.
  - The values are saved whole in the session, so a very large field stays in it until the next request.
  - The session is opened only when a form fails or when a page calls `old()` or `errors()`.

### Monolog
[Monolog][monolog-doc] as the logger of Touch and of your application. It needs Monolog 3. Install the package and add
the provider before `Application::create()`:

```bash
composer require monolog/monolog
```

```php
use Touch\Plugin\Monolog\MonologProvider;

$kernel = new Kernel(dirname(__DIR__));
$kernel->addProvider(new MonologProvider());
$app = Application::create($kernel);
```

It registers `Psr\Log\LoggerInterface`, so every `500` goes to it (see [Logging](#logging)), and `Monolog\Logger`, the
same instance, to add handlers or processors. The `logging` key of `config.yml` is optional, and so is each option:

```yml
logging:
  path: ${LOG_PATH:-php://stderr} # default: php://stderr, what Docker expects
  level: ${LOG_LEVEL:-debug} # default: debug. A PSR-3 level: what is below it is not written
  format: json # line (default) or json, for the logs that a cloud reads
  channel: api # default: app
```

A relative `path` is relative to the directory of `config.yml`, and its directories are created. A record that cannot
be written there goes to `error_log()`, as without Monolog. Both formats write one line per record, with the stack
trace of the exceptions; in `line`, line breaks become spaces or `\n` and the other control characters are escaped, so
that a client cannot forge log lines. An unknown option or an invalid value throws `InvalidArgumentException` when the
application is created. Files are not rotated: use logrotate, or add your own handler.

For anything else, define your own `LoggerInterface` in a file of the
[`definitions`](#3-optional-config-keys) config key, which wins over the providers. One added with
`$kernel->getBuilder()->addDefinitions()` before `Application::create()` does not: the provider replaces it.

If `monolog/monolog` is not installed, the provider throws `MissingPackageException` when the application is created.

## Ecosystem
### Routing
Routes map a method and a path to a handler: a closure, `[Controller::class, "method"]` or an invokable class.

```php
<?php
// code ...
$app->route()->get("/", fn () => Response::json(["message" => "My index"]));
$app->route()->post("/login", [AuthController::class, "login"]);
// AuthController.php
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Touch\Http\Response;

class AuthController
{
    public function login(ServerRequestInterface $request): ResponseInterface
    {
        // code..
        return Response::json(["token" => "..."]);
    }
}
```
`map()` takes a list of methods too: `$app->route()->map(["GET", "POST"], "/items", $handler)`.

A path that exists but not for the request's method answers `405` with an `Allow` header that lists its methods.
`HEAD` is answered by the `GET` route (PHP sends no body), and `OPTIONS` is answered automatically:

```text
GET  /login  → 405  Allow: POST, OPTIONS     problem+json body
POST /       → 405  Allow: GET, HEAD, OPTIONS
OPTIONS /    → 200  Allow: GET, HEAD, OPTIONS
```

`$app->route()->getRoutes()` lists the routes, and `$app->route()->handlerOf($route)` gives the handler of one as it
was defined, without creating its controller.

See the [league/route documentation][routing-doc] for everything the router can do. Touch adds a few helpers:

#### Named routes
Name a route with `setName()` and build its URL with `generateUrl()`, so that paths are written in one place. It works
with [groups](#grouping-routes) too, and gives the path with their prefix:

```php
<?php
// code ...
$app->route()->get("/users/{id:number}", [UserController::class, "show"])->setName("users.show");

$app->route()->generateUrl("users.show", ["id" => 5]);              // /users/5
$app->route()->generateUrl("users.show", ["id" => 5, "page" => 2]); // /users/5?page=2
$app->route()->generateUrl("users.show");                           // InvalidArgumentException, with the message
// Missing required parameters {id:number} for route "users.show"
```

`generateUrl()` puts the parameters of the path as they are: encode with `rawurlencode()` a value that could have a
`/`, a `?`, a `#` or a space. The ones that go to the query are encoded. A parameter of the route being served that you
leave out is taken from its URL. The `$args` of a route come as they are in the URL, without decoding them: use
`rawurldecode()` if you need the text.

The URL has no scheme nor host. For an absolute one, resolve it against the URI of the request, which behind a proxy
is the one the client used (see [Trusted proxies](#trusted-proxies)):

```php
<?php
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;

$app->route()->post("/users", function (Request $request) use ($app) {
    // create the user...
    $path = $app->route()->generateUrl("users.show", ["id" => 5]);
    $url = (string) UriResolver::resolve($request->getUri(), new Uri($path)); // https://api.example.com/users/5

    return Response::created(["id" => 5], $url);
});
```

The host of the request is the one the client sent or, behind a trusted proxy, the one of `X-Forwarded-Host`. For a
link that leaves the response, such as one in an email, use a base URL of your configuration instead.

#### Request class
A handler receives a PSR-7 request; type the parameter as `Touch\Http\Request` to get `query()`, `body()` and
[`validate()`](#validation):

```php
<?php
// code ...
use Touch\Http\Request;
use Touch\Http\Response;

$app->route()->put("/users/{id:number}", function (Request $request, array $args) {
    $request->query("page");           // ?page=2, or null; the second argument is the default value
    $request->body();                  // every field sent by the client, as an array
    $request->body("name");            // one field, or null when it is missing
    $request->body("role", "user");    // ...or the default value
    $request->body("address")["city"]; // nested values are arrays too
    $request->clientIp();              // the IP of the client, also behind a trusted proxy

    return Response::json(["id" => $args["id"], "name" => $request->body("name")]);
});
```

`body()` gives the same array for a JSON body and for an HTML form (`application/x-www-form-urlencoded` or
`multipart/form-data`), in `POST`, `PUT`, `PATCH` and any other method (PHP only parses forms by itself in `POST`;
Touch uses `request_parse_body()` for the rest). A body whose `Content-Type` says JSON (`application/json`, or a
`+json` type such as `application/merge-patch+json`) and that is not valid JSON answers `400` when the route reads it:
`body()` and `validate()` throw `BadRequestException`, with the reason in `detail`. An empty body, or one with only
whitespace, gives `[]`. Without a JSON `Content-Type` nothing is an error: a body that is neither JSON nor a form, and
a malformed form, give `[]`. Files of a `multipart/form-data` body come from PSR-7's `getUploadedFiles()`:

```php
<?php
// code ...
use League\Route\Http\Exception\BadRequestException;
use Psr\Http\Message\UploadedFileInterface;

$app->route()->post("/avatar", function (Request $request) {
    $avatar = $request->getUploadedFiles()["avatar"] ?? null;
    if (!$avatar instanceof UploadedFileInterface || $avatar->getError() !== UPLOAD_ERR_OK) {
        throw new BadRequestException("The avatar file is missing");
    }
    $name = bin2hex(random_bytes(16));
    $avatar->moveTo("/var/app/uploads/" . $name);

    return Response::json(["id" => $name], 201);
});
```

Never use the client's file name (`getClientFilename()`) or media type to store the file, and keep uploads out of the
public directory: a client could upload a `.php` file and run it.

A `Request` is immutable, like any PSR-7 request: its `with*()` methods leave it as it was and return a copy, and the
copy is a `Touch\Http\Request` (not only a PSR-7 interface), so what you chain keeps `query()`, `body()` and
`validate()`. A [middleware](#middleware) can pass a changed request on and the route still receives a `Request`:

```php
<?php
// code ...
return $handler->handle($request->withAttribute("user", $user)); // the handler gets a Touch\Http\Request
```

#### Validation
`$request->validate()` checks the body with [Valitron][valitron-doc] rules, in the format of its `mapFieldRules()`: a
list of rules for each field, where a rule is a name or an array `[name, argument, ...]`. It returns the validated
data, or answers `422` when something is not valid. A body that is [malformed JSON](#request-class) is not a `422`: it
answers `400` before any rule runs.

```php
<?php
// code ...
$app->route()->post("/users", function (Request $request) {
    $data = $request->validate([
        "email" => ["required", "email"],
        "age" => ["integer", ["min", 18]],
        "address.city" => ["required"],  // a nested value
        "tags.*" => [["lengthMax", 20]], // every item of a list
    ]);

    return Response::json($data, 201);
});
```

```json
{
  "type": "about:blank",
  "title": "Unprocessable Entity",
  "status": 422,
  "errors": {
    "email": ["Email is not a valid email address"],
    "age": ["Age must be at least 18"]
  }
}
```

`errors` has the messages of every value that failed, with its position in a list (`tags.1`). See the
[list of Valitron rules][valitron-rules]. To use your own text, add `"message"` to the rule:
`"email" => [["required", "message" => "Tell us your email"], "email"]`.

`validate()` returns only the fields that have rules, so `$data` above never holds an `is_admin` the client added
(mass assignment). A rule for a whole object (`address`) returns it as it arrived: give rules to its parts instead. A
field with rules that did not arrive is missing from the result, and an explicit `null` is kept.
Rules for a field and for a part of it (`address` and `address.city`) keep only the part; the rest of `address` is
dropped. Values keep the type they arrived with: a number in a query string is still a string.

To validate something else pass it as the second argument, for example the query string:

```php
<?php
// code ...
$params = $request->validate(["q" => ["required"], "page" => ["integer", ["min", 1]]], $request->query());
```

An array sent where a rule expects text (`{"name": ["x"]}` for `alpha`) is a validation error (`Name is invalid`), not a
`500`, and so is text where `address.city` or `tags.*` need an object or a list. A `*` rule checks the items that
arrived; to require the list itself add a rule for it: `"tags" => ["required", "array"]`. An unknown rule, or an error inside a rule you added with `Validator::addRule()`, is a bug in your code and
answers `500`.

For checks that need your application, like an email that is already registered, throw `ValidationException` yourself
with the same shape of `errors`; the optional message goes in `detail`:

```php
<?php
// code ...
use Touch\Http\ValidationException;

if ($users->exists($data["email"])) {
    throw new ValidationException(["email" => ["This email is already registered"]]);
}
```

Outside a request (a command, a queue job, an imported file) use `Touch\Http\InputValidator` with the same rules:
`(new InputValidator($rules))->validate($data)` returns only the fields that have rules and throws the same
`ValidationException`, whose `errors()` method gives the messages of each field.

```php
<?php
// code ...
use Touch\Http\InputValidator;

$validator = new InputValidator(["email" => ["required", "email"], "age" => ["integer", ["min", 18]]]);
$data = $validator->validate($row); // only `email` and `age`
```

#### Arguments of the routes
A route is called with `($request, $args)`: the request and the parameters of its path. To call some routes with other
arguments, for example a typed object, implement `Touch\Http\ArgumentResolver` and register it in the container,
before creating the application (or in a service provider). This one gives a `Pagination` to the routes that ask for
one as their first parameter:

```php
<?php
use Psr\Http\Message\ServerRequestInterface;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\ArgumentResolver;

final class Pagination
{
    public function __construct(public readonly int $page) {}
}

final class PaginationResolver implements ArgumentResolver
{
    public function resolve(callable $handler, ServerRequestInterface $request, array $args): ?array
    {
        $parameters = (new ReflectionFunction(Closure::fromCallable($handler)))->getParameters();
        $type = ($parameters[0] ?? null)?->getType();
        if (!$type instanceof ReflectionNamedType || $type->getName() !== Pagination::class) {
            return null; // not one of mine: the route gets ($request, $args)
        }

        return [new Pagination(max(1, (int) ($request->getQueryParams()["page"] ?? 1)))];
    }
}

$kernel = new Kernel(dirname(__DIR__));
$kernel->getBuilder()->addDefinitions([ArgumentResolver::class => \DI\autowire(PaginationResolver::class)]);
$app = Application::create($kernel);

$app->route()->get("/users", fn(Pagination $pagination) => ["page" => $pagination->page]); // GET /users?page=2
```

- `$handler` is the route ready to be called: a closure, `[$object, "method"]` with the object of the container, or an
  invokable object. Its parameters can be read with reflection, as above.
- Return the arguments as a list, in order, or by parameter name (`["pagination" => $pagination]`). `null` calls the
  route with `($request, $args)`, so return it for every route you do not know.
- Positional arguments go before named ones, every required parameter needs a value and `[]` calls the route with none.
  Arguments the route cannot take, such as an unknown name, are a bug: a logged `500`.
- The resolver runs after the middleware of the route and of its group, so a request they reject never reaches it. It
  is not called for the automatic `OPTIONS` answer.
- What it throws is answered as if the route had thrown it: a [`ValidationException`](#validation) is a `422`, an HTTP
  exception keeps its status (a [malformed JSON body](#request-class) is a `400`), and anything else is a logged `500`.
- The resolver only chooses the arguments: what the route returns becomes the response as usual.
- There is one resolver per application. To combine several, make one that asks them in turn.

#### Response class
A route handler returns a `Psr\Http\Message\ResponseInterface`
([see doc](https://route.thephpleague.com/7.x/usage/)); `Touch\Http\Response` builds the common ones:

```php
<?php
// code ...
// return json, $status is optional and 200 is default value
// first argument can be an array or an object
$app->route()->get("/api/v1/json", fn () => Response::json(["message" => "It's okay"], 200));

// return html or text plain, $status is optional and 200 is default value
$app->route()->get("/html", fn () => Response::html("<h3>My first app</h3>", 200));
```

If the data cannot be encoded as JSON (`NAN`, `INF`, invalid UTF-8), `Response::json()` throws a `JsonException`, which
answers a `500` that is logged, see [Errors](#errors).

`Response::redirect($url, $status)` answers with a `Location` header and an empty body. The status is `302` by default,
and only `301`, `302`, `303`, `307` and `308` are accepted. After a `POST`, use `303`: the browser follows it with a
`GET`, so reloading the page does not send the form again.

```php
<?php
// code ...
$app->route()->post("/users", function (Request $request) {
    // create the user...
    return Response::redirect("/users", 303);
});
```

Never redirect to a URL that comes from the request (`?next=...`) without checking it: an attacker could send your
users to another site with a link to yours (open redirect). Accept only the paths you expect.

`Response::created($data, $location)` answers `201` with a `Location` header and the data as JSON, or without body if
`$data` is `null`. `Response::noContent()` answers `204`, without body nor `Content-Type`. A `204` or an empty `201`
never gets `application/json`, also when a route builds it by hand, because it has no content:

```php
<?php
// code ...
$app->route()->post("/users", fn () => Response::created(["id" => 5], "/users/5"));
$app->route()->delete("/users/{id:number}", fn () => Response::noContent());
```

`Response::download($file, $name, $contentType)` sends a file that the client saves (`Content-Disposition:
attachment`), from a path or from a PSR-7 stream, without loading it into memory:

```php
<?php
// code ...
use GuzzleHttp\Psr7\Utils;
use League\Route\Http\Exception\NotFoundException;

$app->route()->get("/invoices/{name}", function (Request $request, array $args) {
    // basename() keeps the path inside the directory: "../config.yml" is not a file of it
    $path = __DIR__ . "/../var/invoices/" . basename(rawurldecode($args["name"]));
    if (!is_file($path)) {
        throw new NotFoundException();
    }

    return Response::download($path, contentType: "application/pdf");
});

// something generated: the name is required with a stream
$app->route()->get("/users.csv", fn () => Response::download(
    Utils::streamFor("id,name\n5,Ana\n"),
    "users.csv",
    "text/csv",
));
```

- **Check the path yourself** when part of it comes from the request (path traversal): `basename()` as above or, with
  subdirectories, `realpath()` and a check that the result starts with the real directory followed by `/`. Check too
  that the user may see that file.
- The name is the base name of the path unless you give another. A name that is not ASCII is sent as `filename*`
  (RFC 6266), with an ASCII version for old clients; quotes, path separators and control characters cannot break the
  header.
- The `Content-Type` is `application/octet-stream` unless you give one, and it is never guessed from the content: a
  browser could run as HTML what a user uploaded. `X-Content-Type-Options: nosniff` stops the browser from guessing.
- A path that does not exist, is a directory or cannot be read throws a `RuntimeException` when you call
  `download()`, a `500` that is logged. Answer `404` yourself for a file that may be missing.

#### Grouping routes
Routes can be grouped ([see docs](https://route.thephpleague.com/7.x/routes/)); `Touch\Http\Route` lets you define
a group in its own class.

```php
<?php
// index file
$app->route()->group('/admin', new AdminRoutes);
// AdminRoutes.php
use League\Route\RouteGroup;
use Touch\Http\Response;
use Touch\Http\Route;

class AdminRoutes extends Route
{
    protected function routes(RouteGroup $group)
    {
        $group->get('/users', [UserController::class, "create"]);
        $group->get('/list-users', fn() => Response::html("<!-- list users -->"));
    }
}
// routes created
// GET /admin/users -> create method of UserController class
// GET /admin/list-users -> anonymous closure
```

### Middleware
Touch accepts [PSR-15](https://www.php-fig.org/psr/psr-15/) middleware (`Psr\Http\Server\MiddlewareInterface`).
Globally and in the third parameter of `group()` you can pass an instance, a class name or a
[container alias](#middleware-by-alias). On routes and chained groups you pass an instance, or use `lazyMiddleware()`
for a class name or an alias. Names are resolved with the container when the request is dispatched, but globally and in
`group()` they are validated when registered: a name that is neither a middleware class nor an alias of the container
throws `InvalidArgumentException` immediately.

```php
<?php
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Touch\Http\Response;

class AuthMiddleware implements MiddlewareInterface
{
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        if (count($request->getHeader('Authorization')) === 0) {
            return Response::json(['message' => 'Unauthorized'], 401);
        }
        return $handler->handle($request);
    }
}

// ApiKeyMiddleware is defined the same way, checking the X-API-KEY header instead
```

Global `middleware()` runs only when a route matches, and inside the error handler: it does not run on 404/405
responses, and it does not see the final 500 response. To wrap the whole dispatch, use `wrap()`: it takes an instance,
runs on every request (including 404 and 405) and outside the error handler, so it sees the final response, 500s
included. Wrappers run in the order they are added (the first one is the outermost). This is how plugins such as
Clockwork hook in.

```php
$app->route()->wrap(new AccessLogMiddleware());
```

With `outermost: true`, a wrapper goes outside the ones already added, for one that has to see what all of them do,
such as a profiler (if several ask for it, the last one added is the outermost):

```php
$app->route()->wrap(new TimingMiddleware(), outermost: true);
```

```php
<?php
use League\Route\RouteGroup;

// Global: applies to every route; accepts a class name, an instance or an array of both (applied in order)
$app->route()->middleware(AuthMiddleware::class);

// Per route: chained on the route, use an instance or lazyMiddleware() for a class name
// (resolved with the container). middleware() on a route only accepts instances.
$app->route()
    ->get('/api/hello', fn() => Response::json(['message' => 'hello']))
    ->lazyMiddleware(AuthMiddleware::class);

// Per group: chained on the group (same rule: instance, lazyMiddleware or lazyMiddlewares)...
$app->route()
    ->group('/api/v1', fn(RouteGroup $group) => $group->get('/hello', fn() => Response::json([])))
    ->lazyMiddleware(AuthMiddleware::class);

// ...or as the third parameter of group(): a class name, an instance or an array mixing both
$app->route()->group('/api/v2', new AdminRoutes, AuthMiddleware::class);
$app->route()->group('/api/v3', new AdminRoutes, [AuthMiddleware::class, new ApiKeyMiddleware()]);
```

#### Middleware by alias
An alias is useful for a middleware that needs configuration, or to use the same class with different options.
Register it in the container before creating the application (or in a service provider):

```php
<?php
$kernel = new Kernel(dirname(__DIR__));
$kernel->getBuilder()->addDefinitions([
    'throttle.login' => fn() => new ThrottleMiddleware(limit: 5),
    'throttle.api' => fn() => new ThrottleMiddleware(limit: 100),
]);
$app = Application::create($kernel);

$app->route()->group('/api', new ApiRoutes, 'throttle.api');
$app->route()->post('/login', [AuthController::class, 'login'])->lazyMiddleware('throttle.login');
```

### CORS
A browser only lets a page of another origin (another scheme, host or port) read the responses of your API if they
have the CORS headers. `Touch\Http\CorsMiddleware` adds them. Give it the origins of your frontends and wrap the
router with it:

```yml
frontend_url: ${FRONTEND_URL:-http://localhost:5173}
```

```php
use Touch\Http\CorsMiddleware;

$app->route()->wrap(new CorsMiddleware(origins: [$app->config('frontend_url')]));
```

| Argument | Default | Meaning |
|---|---|---|
| `origins` | required | Exact origins (`scheme://host[:port]`), or `['*']` for any origin |
| `methods` | `['*']` | Methods a preflight allows; `['*']` allows the one it asks for |
| `headers` | `['*']` | Request headers a preflight allows; `['*']` allows those it asks for |
| `exposedHeaders` | `[]` | Response headers that JavaScript can read, besides the safelisted ones |
| `credentials` | `false` | Whether the browser can send cookies and HTTP authentication |
| `maxAge` | `null` | Seconds a browser can keep a preflight answer (`Access-Control-Max-Age`); `null` sends nothing |

An origin is compared as text with the `Origin` header, so write it as a browser does: lowercase, without path or
trailing `/`, and without the default port (`https://app.example.com`, not `https://App.example.com:443/`). One that
could never match throws `InvalidArgumentException`. Patterns such as `https://*.example.com` are not supported.

**Use `wrap()`, not `middleware()`.** A global `middleware()` does not run on a `404` or a `405`, nor see the final
`500`, and the browser hides from JavaScript a response without CORS headers: your frontend would only see a network
error. With `wrap()`, every response has them, errors included. Add it before other wrappers that can answer by
themselves, so that their responses have the headers too.

**Preflight.** Before many requests (a JSON body, an `Authorization` header...) the browser asks for permission with
an `OPTIONS` request, without credentials. The one of an allowed origin is answered by the middleware with a `204`,
before the router, so an authentication middleware does not reject it with a `401`. The one of another origin goes on
to the router, gets no `Access-Control-Allow-Origin`, and the browser blocks the request. CORS is not access control:
it only restricts browsers, so your API still needs authentication.

**Credentials.** With `credentials: true` the browser can send the cookies of your API from those origins (the page
also has to ask for it, with `credentials: 'include'` in `fetch()`). It cannot be combined with `['*']`: any website
could then read your API with the cookies of your user. Neither can the `'null'` origin, for the same reason: any
website can send it from a sandboxed iframe. Both throw `InvalidArgumentException`. Without credentials, `'null'` is
allowed only if you list it, or with `['*']`.

**Exposed headers.** JavaScript reads only a few response headers, such as `Content-Type`. To read the `Location` of
a `201` or a header of yours, list it:

```php
$app->route()->wrap(new CorsMiddleware(
    origins: ['https://app.example.com'],
    exposedHeaders: ['Location', 'X-Total-Count'],
));
```

**Caches.** With a list of origins, every response has `Vary: Origin`, also without an allowed origin, so that a
cache does not serve to one origin the headers of another. It is added to the `Vary` the response already has. With
`['*']`, every response has `Access-Control-Allow-Origin: *`, also to a request without `Origin`, so it needs no
`Vary`.

### Rate limiting
`Touch\Http\RateLimit` is a middleware that limits how many requests of each client a route or a group accepts.
Nothing is limited until you add it. It counts them in a [PSR-6][psr6] cache pool: any one, such as those of
[Symfony Cache][symfony-cache] (files, Redis, APCu...).

```bash
composer require symfony/cache
```

```php
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Touch\Http\CacheRateLimitStorage;
use Touch\Http\RateLimit;

$storage = new CacheRateLimitStorage(new FilesystemAdapter('rate', directory: dirname(__DIR__) . '/var/rate-limit'));

// On a route: 5 attempts per minute
$app->route()->post('/login', [AuthController::class, 'login'])
    ->middleware(new RateLimit($storage, 'login', max: 5, perSeconds: 60));

// On a group, chained or as the third parameter of group()
$app->route()->group('/api', new ApiRoutes, new RateLimit($storage, 'api', max: 100, perSeconds: 60));
```

A pool from your container, if you defined one, works too. The middleware is meant for routes and groups: with
`wrap()` it would also count the `404` and `405` responses, and as a global `middleware()` the automatic answers to
`OPTIONS`. A `HEAD` request counts like a `GET`.

It is a token bucket: each client has `max` tokens, a request spends one, and they come back little by little, `max`
every `perSeconds`. So a client can send a burst of `max` requests, and then one every `perSeconds / max` seconds.
The name of a limit is what its requests are counted under: limits with different names are independent, and the same
name on several routes shares one bucket.

A response that passes has `X-RateLimit-Limit` and `X-RateLimit-Remaining` (with two limits on a route, those of the
outer one; an error thrown by the route does not have them). With no tokens left, the route does not run and the answer
is a `429` like any other [error](#errors), with those headers and `Retry-After`, the seconds to wait. For a page of
another origin to read them, list them in the `exposedHeaders` of [CORS](#cors).

**The client** is its IP, `$request->clientIp()`; an IPv6 one counts by its /64 prefix, since one client usually has
all of it. Behind a proxy set [`trusted_proxies`](#trusted-proxies), or all your clients are the proxy and share one
bucket, as do the requests without an address (no `REMOTE_ADDR`, as in some CLI setups). The cache key is a hash: the
IPs are not written in it, but it is not encryption, and whoever can read the cache could still guess them.

With authentication, `by` says who the client is, such as the id of the user that your authentication middleware (added
before this one) left in the request:

```php
new RateLimit($storage, 'api', max: 100, perSeconds: 60, by: fn($request) => $request->getAttribute('user_id'));
```

It gives a string or an integer; with `null` or `''`, as for an anonymous visitor here, the client is the IP. Use only
what your authentication left on the request, never a header or anything else the client sends: it could pick any
bucket, and a new one for each request.

`max` goes up to 1,000,000 and `perSeconds` up to 31,536,000 (a year).

**It is not atomic.** PSR-6 cannot lock a bucket while it is used, so requests of one client that arrive at the same
time may let a few more than the limit pass. For an exact one, implement `Touch\Http\RateLimitStorage` on something
that can do it in one step, such as a Redis script.

**If the cache fails**, because the pool throws or cannot save, the request is answered with a `500`, which is logged.

## Public API and versioning
From the first stable release Touch follows [semantic versioning](https://semver.org): a minor or patch release does
not break the public API, and only a major one can.

- What is marked `@api` in its docblock is public API and does not break within 1.x: the classes and interfaces, with
  their public methods and constants (and the protected ones of the classes meant to be extended).
- What is marked `@internal`, a whole class or a member of an `@api` class, can change or disappear in any version.
  Static analysers such as Psalm and PHPStan can report it when your code uses it.
- Public classes are `final` unless they are an extension point: compose them or wrap them instead of extending them.
  The extension points are service providers (`ServiceProvider`, `TerminableProvider`, `CachingProvider` and the base
  class `AbstractServiceProvider`), `Route` and PSR-15 middleware. The exceptions can be extended too.
- Besides the `@api` classes, the public API includes the types of the packages Touch is built on: PHP-DI's
  `Container` and `ContainerBuilder`, Guzzle's PSR-7 messages, and league/route's router, routes and groups (`Router`
  extends league/route's router, so all its methods are available). Touch moves to a new major version of those
  packages only in a new major version of its own.

The `@api` classes, by namespace:

| Namespace | Classes |
|---|---|
| `Touch` | `Application` |
| `Touch\Core` | `Kernel` |
| `Touch\Core\Contracts` | `ServiceProvider`, `TerminableProvider`, `CachingProvider`, `AbstractServiceProvider` |
| `Touch\Http` | `Request`, `Response`, `Route`, `Router`, `CorsMiddleware`, `TouchStrategy`, `InputValidator`, `ValidationException`, `HtmlErrorRenderer`, `ArgumentResolver`, `RateLimit`, `RateLimitStorage`, `CacheRateLimitStorage`, `RateLimitResult` |
| `Touch\Exceptions` | `InvalidConfigException`, `ConfigNotFoundException`, `MissingPackageException` |
| `Touch\Plugin\Twig` | `TwigProvider`, `EngineTemplate` |
| `Touch\Plugin\Eloquent` | `EloquentProvider` |
| `Touch\Plugin\Monolog` | `MonologProvider` |
| `Touch\Plugin\Session` | `SessionProvider`, `CsrfMiddleware`, `CsrfToken`, `FormMiddleware`, `PreviousForm` |
| `Touch\Plugin\Whoops` | `WhoopsProvider` |
| `Touch\Plugin\Clockwork` | `ClockworkProvider` |

Three members of these classes are `@internal`: `Application::__construct()` (create the application with
`Application::create()`), `Kernel::build()` (`Application::create()` calls it) and `Request::REJECTION`.

## Upgrading from v1.0.5-alpha
- `symfony/yaml` 6 is no longer supported: Touch needs 7.4, or 8.1 and later. Two things can break a `config.yml` that
  worked with version 6:
  - A repeated key whose first value is empty (`password:` and, further down, `password: secret`). Version 6 accepted
    it, but with version 8 the application does not start: keep only one.
  - `!php/const:NAME` used as a key is now `!php/const NAME`.
- Touch sends responses with its own emitter, so `lune/http-emitter` is no longer installed. If your code uses it,
  require it in your own `composer.json`.
- Cookies set with `setcookie()` or by PHP sessions are no longer lost when the response has a `Set-Cookie` header.
- `204` and `304` responses no longer carry `Content-Length: 0`.
- Touch uses league/route 7 (before, 5) and `psr/http-message` 2. A class of yours that implements a PSR-7 interface,
  or extends an implementation of your own, needs the return types of version 2. See league/route's
  [upgrade guide](https://route.thephpleague.com/7.x/upgrade).
- A route can no longer be changed after the first request has been served: `middleware()`, `setHost()` and the like
  throw `LogicException`.
- A fixed route declared after a variable route that also covers it (`/users/{id}` with `setName()`, then
  `/users/me`) now fails on every request, as it already did without a name: declare the fixed route first.
- `Router::getRouteData()` is gone: use `getRoutesData()`.
- The automatic answers to `OPTIONS` are no longer registered routes, so they cannot clash with yours:
  `GET /users/{id}` with `POST /users/{user}` used to answer `500` on every request of the application. Their `Allow`
  header lists the methods of every route that meets the path.
- The `Touch\Http\ValidRequest` trait is gone. In a route or a controller use `$request->validate($rules, $data)`;
  outside a request use `InputValidator`, see [Validation](#validation). Both throw a `ValidationException`, which
  answers `422`, instead of returning `false`, and return only the fields that have rules.
- Two exceptions have new names, with no alias for the old ones: `Touch\Exceptions\BadStructBasicConfig` is now
  `InvalidConfigException` and `Touch\Exceptions\NotExistsConfig` is now `ConfigNotFoundException`. Their constructors
  are the ones of `Exception`.
- These classes are now `final`: `Application`, `Kernel`, `Request`, `Response`, `Router`, `TouchStrategy`,
  `TwigProvider`, `EngineTemplate`, `EloquentProvider`, `WhoopsProvider` and `ClockworkProvider`. Compose them instead
  of extending them, as [Public API and versioning](#public-api-and-versioning) explains. Their `protected` members
  are now `private`.
- `Touch\Http\ThrowableHandler`, the classes of `Touch\Core\Factories` and `Touch\Plugin\Clockwork\TwigDataSource`
  are `@internal` and are `final` too.
- `Application::__construct()`, `Kernel::build()` and `Request::REJECTION` are `@internal`, see
  [Public API and versioning](#public-api-and-versioning).
- `Kernel::getContainer()` before `Application::create()` throws a `LogicException` (before, an `Exception`).
- `Response::json()` throws a `JsonException` when the data cannot be encoded as JSON. Before, it answered `200` with
  an empty body.
- The default log (`error_log()`) has one line per record: the line breaks of the message and of the stack trace are
  written as `\n` and the other control characters as `\xHH`. Before, a record took several lines.

## Upgrading from v1.0.4-alpha
- Errors are `application/problem+json` (RFC 9457) instead of league/route's own format, and that includes the `404`
  and `405` of the router. Clients that read `status_code` or `reason_phrase` must read `status`, `title` and `detail`:

  ```text
  before  Content-Type: application/json
          {"status_code":400,"reason_phrase":"Invalid id"}
  after   Content-Type: application/problem+json
          {"type":"about:blank","title":"Bad Request","status":400,"detail":"Invalid id"}
  ```
- The status line carries the standard phrase (`400 Bad Request`), no longer the exception message.
- `500` responses are logged to the container's `Psr\Log\LoggerInterface` or, if there is none, to `error_log()`
  (see [Errors](#errors)). `psr/log` is now a dependency.
- `Request::body()` returns an array, not an object: `$request->body()->name` becomes `$request->body('name')` (or
  `$request->body()['name']`), and nested JSON objects are arrays too. `body('name')` works as before.
- Form bodies are read as forms. `application/x-www-form-urlencoded` and `multipart/form-data` bodies are parsed (in
  `PUT` and `PATCH` too) and `body()` returns their fields, so a client that sends JSON with a form `Content-Type`
  must send `Content-Type: application/json` instead. `curl -d '{"a":1}'` without `-H` sends the urlencoded one, and
  `body()` used to decode it as JSON anyway. See [Request class](#request-class).
- A class that extends `Touch\Http\Request` and uses the `ValidRequest` trait no longer loads, because `Request` has
  its own public `validate()`: remove the trait and use [that method](#validation). The trait works as before in any
  other class, such as a controller.
- The Eloquent plugin needs `illuminate/database` (and `illuminate/events`) 12 or 13. Version 10 no longer gets security
  fixes, and Composer refuses to install it because its `nesbot/carbon` 2 has security advisories. Run
  `composer require illuminate/database:^13.0 -W` and check Laravel's [upgrade guide](https://laravel.com/docs/upgrade).
  It brings Carbon 3, where `diffInDays()` and the other `diffIn...()` methods return a signed float.

## Upgrading from v1.0.3-alpha
- `new Kernel()` needs the project directory (or the path of the config file): `new Kernel(dirname(__DIR__))`. It
  no longer guesses it from the calling file.
- Twig, Eloquent, Whoops and Clockwork are now plugins. Install the packages you use (`composer require twig/twig
  illuminate/database`, `composer require --dev filp/whoops itsgoingd/clockwork`) and register their providers with
  `$kernel->addProvider(...)` before `Application::create()`, see [Plugins](#plugins).
- `Touch\Http\EngineTemplate` is now `Touch\Plugin\Twig\EngineTemplate`, and Twig is in the container as
  `Twig\Environment::class` instead of `"twig"`.
- Eloquent models now get their connection (before they had none). A relative sqlite `path` is relative to the
  directory of `config.yml`, not to the working directory, and the file must exist. MySQL connections use Laravel's
  connector, with `charset` `utf8mb4` by default.
- Whoops and Clockwork are turned on by the new `debug` key instead of `env: local` (`debug` defaults to `true` only
  with `env: local`). Clockwork's web interface moved from `/__clockwork/app` to `/clockwork`, and it needs
  `illuminate/events` to show Eloquent queries.
- An uncaught exception answers a generic `500` without its message, unless `debug` is on (see [Errors](#errors)).
- The container no longer defines the `"whoops"` key nor `Illuminate\Contracts\Events\Dispatcher`, and the
  internal classes `Touch\Core\Clockwork\*` and the Twig, Eloquent and Clockwork factories in
  `Touch\Core\Factories` are gone.
- `nyholm/psr7`, `league/event` and `symfony/var-dumper` are no longer installed with Touch: require them yourself if
  your code uses them.

[phpdi-doc]: https://php-di.org
[phpdi-performance]: https://php-di.org/doc/performances.html
[guzzle-psr7-doc]: https://github.com/guzzle/psr7
[whoops-doc]: https://github.com/filp/whoops
[routing-doc]: https://route.thephpleague.com/
[eloquent-doc]: https://packagist.org/packages/illuminate/database
[twig-doc]: https://twig.symfony.com/
[clockwork-doc]: https://underground.works/clockwork/
[session-doc]: https://docs.mezzio.dev/mezzio-session/
[psr6]: https://www.php-fig.org/psr/psr-6/
[symfony-cache]: https://symfony.com/doc/current/components/cache.html
[flash-doc]: https://docs.mezzio.dev/mezzio-flash/
[monolog-doc]: https://github.com/Seldaek/monolog
[valitron-doc]: https://github.com/vlucas/valitron
[valitron-rules]: https://github.com/vlucas/valitron#built-in-validation-rules
