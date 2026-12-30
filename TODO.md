# TODO de Touch

## Objetivos

Touch es un microframework PHP **API-first**: el núcleo resuelve contenedor, configuración y router para APIs JSON,
y todo lo demás (HTML/Twig, ORM, sesiones, debugging) se incorpora como **plugin o service provider**.

Sirve a tres propósitos a la vez, y cada decisión debe respetar los tres:

- **Mis propios proyectos**: tiene que resolver casos reales, empezando por APIs REST.
- **Librería pública** (`ericktucto/touch` en Packagist): estable, documentada y con versiones predecibles.
- **Aprendizaje y portafolio**: diseño claro y código que se pueda leer y defender.

### Hitos

| Hito | Objetivo | Estado |
|---|---|---|
| Fase 1 · `v1.0.3-alpha` | Núcleo estable para APIs JSON, con una CI que lo garantiza | Publicado |
| Fase 2 · `v1.0.4-alpha` | Núcleo mínimo: Eloquent, Twig, Clockwork y Whoops como plugins | Publicado |
| Fase 3 · `v1.0.5-alpha` | Features para APIs reales: validación, errores, 405, bodies de formulario | Publicado |
| Primera estable · `v1.1.0` | API pública congelada y documentada, tras las fases 2 y 3 | Publicado |
| Fase 4 · `v1.3.0` | Aplicaciones con páginas HTML: errores en HTML, sesiones y CSRF | Publicado |
| Fase 5 · `v1.4.0` | Formularios HTML: volver al formulario con los errores y los valores enviados | Publicado |

## Ahora

Primera estable publicada como `v1.1.0`; después, `v1.1.1` (contenedor compilado de PHP-DI), `v1.2.0` (psalm a
nivel 3, `with*()` de `Request` que devuelven `Request` y la clave `definitions` con el contenedor compilado) y la
Fase 4 como `v1.3.0` (errores en HTML, sesiones y CSRF), `v1.3.1` (Twig 3.32.1 como mínimo), `v1.3.2` (funciones
CSRF de Twig sin token), la Fase 5 como `v1.4.0` (volver al formulario con los errores), `v1.5.0` (las sesiones en
Clockwork y `Router::wrap(outermost: true)`), `v1.5.1` (contraseñas ocultas en lo que guarda Clockwork), `v1.6.0`
(Whoops dentro del router), `v1.7.0` (sesiones en una caché PSR-6), `v1.8.0` (variables de entorno en la
configuración y CORS), `v1.9.0` (respuestas, proxies de confianza, URLs de rutas y Monolog), `v1.9.1` (un
JSON mal formado responde `400`), `v1.10.0` (`ArgumentResolver`, los argumentos de las rutas), `v1.11.0` (límite
de peticiones) y `v1.12.0` (`CachingProvider`, `getKernel()` y `handlerOf()`, para `touch-console`).
Desde `v1.1.0` Touch sigue SemVer (sección "Public API and versioning" del README): un cambio que rompa la API
pública espera a una 2.0. Lo pendiente está en "Más adelante".

## Más adelante

Sin fase asignada, de mayor a menor prioridad.

### Prioridad alta

- [ ] Avisar a mezzio-session-ext de los fallos que Touch arregla en `Touch\Plugin\Session\Persistence` (paso 3 de la
      Fase 4), con un script que reproduzca cada uno: el id que PHP rechaza en strict mode y que Mezzio sigue usando,
      el strict mode que queda apagado tras regenerar, el id viejo que conserva sus datos con `non_locking` y el
      `$_SESSION` de la petición anterior en un proceso de larga vida. Al menos dos tocan la seguridad (ese
      `$_SESSION`, que puede dar a un usuario los datos de otro, y el strict mode apagado): decidir si van por su canal
      privado de seguridad en vez de en issues públicas. **Necesita al autor:** elegir el canal y enviarlo desde su
      cuenta. Antes hay que rehacer los scripts, que se perdieron.

### Para APIs (del análisis del 2026-12-27)

Por lo común que es en una API, con su tamaño: pequeño (una o dos clases, sin cambiar lo que hay), mediano (varias
decisiones de diseño) o grande (un plugin o un sistema entero). Cada una dice si se puede hacer **sin ayuda**
(decisiones habituales que se toman con el plan y quedan anotadas en él) o si **necesita al autor** (una decisión
que cambia lo que hace Touch, o algo que solo puede hacer él).

- [ ] Más adelante aún: OpenAPI desde las rutas y `validate()`, modo worker (FrankenPHP, RoadRunner), eventos
      (PSR-14), caché como servicio y caché HTTP (`ETag`), correo y colas, traducción de los mensajes de validación,
      ruta de salud y modo mantenimiento, y rutas con atributos.

### En proyectos aparte

El 2026-12-28 el autor decidió que estas van en proyectos aparte, cada uno con su repositorio y su paquete: así el
núcleo sigue mínimo y cada paquete trae sus dependencias (una librería de JWT, Pest, PHPUnit) solo a quien lo
instala. Usan Touch como cualquier aplicación, así que todo lo que necesiten de Touch tiene que ser `@api`; si falta
algo, se añade a Touch en una versión menor. Touch no los conoce. **Necesitan al autor**, además de lo que dice cada
una: crear el repositorio en GitHub y el paquete en Packagist con su cuenta.

- [ ] `touch-auth`: autenticación por token (Bearer, API keys o JWT). Grande. **Necesita al autor:** tokens opacos
      guardados en la base de datos o JWT (y con qué librería), de dónde sale el usuario, y si hay permisos por token.
- [x] `touch-pest-testing` y `touch-phpunit-testing`: cliente de tests, que envía una petición a la aplicación sin
      servidor y comprueba la respuesta. Mediano. Uno por cada framework de tests, así ninguno obliga a instalar el
      otro. El 2026-12-30 el autor decidió:
      - lo que comparten va en `touch-phpunit-testing`, y `touch-pest-testing` lo requiere. Pest corre sobre PHPUnit
        (Pest 5 pide `phpunit/phpunit ^13.4`), así que a quien usa Pest no le llega nada de más, y el código está en un
        solo lugar;
      - los métodos se llaman como en Laravel: `postJson()` envía JSON y `post()` un formulario. Cada test dice qué
        envía, y muchos ya conocen esos nombres;
      - cada test carga la aplicación de `bootstrap/app.php`, como `touch-console`, y tiene la suya. Un método se
        puede sobrescribir para crearla de otra forma;
      - con Pest, funciones como `postJson()` que devuelven la misma respuesta, con los mismos `assert`. Así hay una
        sola API que aprender, sin `expect()` aparte.
      El plan está en el `TODO.md` de `touch-phpunit-testing`. Touch no cambia. Los dos se publicaron en Packagist
      como `v0.1.0` el 2026-12-30, con la CI de GitHub en cola por un incidente de Actions: se comprobaron en local
      con PHPUnit 13 y 12, y Pest 5 y 4.
- [x] `touch-console`: la consola. Grande. Decidido por el autor el 2026-12-29 y publicada en Packagist como
      `v0.1.0` el mismo día; el plan está en "Hecho", y lo que sigue, en el `TODO.md` de ese repositorio.
- [ ] `touch-eloquent`: el plugin de Eloquent fuera de Touch, con migraciones y sus comandos. Grande. El
      2026-12-29 el autor decidió llamarlo así (antes `touch-migrations`) y que el plugin `Touch\Plugin\Eloquent`
      salga de Touch para ofrecerse junto con las migraciones. Por ahora se queda como está: la separación se hace en
      la siguiente versión. Lo que se evaluó ese día:
      - se puede: son dos clases y 16 tests. Clockwork no cambia, porque reconoce Eloquent por la entrada
        `Illuminate\Database\Capsule\Manager` del contenedor y no por la clase del provider;
      - `EloquentProvider` es `@api`, así que no puede salir de Touch antes de la 2.0. El camino propuesto:
        `touch-console` `v0.2.0` con un punto de extensión para comandos; `touch-eloquent` `v0.1.0` con
        `Touch\Eloquent\EloquentProvider`, la misma clave `databases` y las mismas entradas del contenedor; Touch
        `v1.13.0` con el provider viejo `@deprecated`; y la 2.0 lo quita;
      - las migraciones usan el `Migrator` de `illuminate/database`, que necesita `illuminate/filesystem` pero no
        `illuminate/console`.
      **Necesita al autor** al planificarlo: si el provider viejo queda `@deprecated` hasta la 2.0 o sale ya con una
      2.0; si los comandos se agregan con una interfaz de `touch-console` o con una clave de `config.yml`; si
      `touch-eloquent` exige `touch-console`; si las migraciones usan `Schema::create` como en Laravel; qué comandos
      trae la `v0.1.0`; y dónde van las migraciones.
- [x] `touch-data`: el body validado a objetos con tipos (DTO). Grande. Decidido por el autor el
      2026-12-28:
      - va en un paquete aparte, y Touch da un punto de extensión pequeño y `@api` para que la ruta reciba el DTO como
        parámetro, ya validado;
      - las dos formas conviven: `validate()` con arrays se queda como está, y quien quiera usa el DTO;
      - lo primero es que se lea fácil, tanto el DTO como el código del paquete;
      - con Valinor (`cuyz/valinor`), no con Symfony Serializer y Validator. Se compararon el 2026-12-28 con el mismo
        DTO (Valinor 2.8.1, Symfony 8.2.2). Valinor es un solo paquete contra 17; lo que dicen los tipos va en los
        tipos (`int<18, max>`, `non-empty-string`, la sintaxis de psalm que ya usa Touch); el código que lo conecta
        es corto; da todos los errores de una vez y sin nombres de clases; y ya mapea una petición PSR-7 a los
        parámetros de una función (`HttpRequest::fromPsr()`, `#[FromRoute]`, `#[FromQuery]`, `#[FromBody]`), que es
        lo que necesita el punto de extensión. Symfony trae más de 50 reglas y sus traducciones, pero separa los
        errores de tipos de los de reglas (el cliente los recibe en dos rondas) y sus mensajes de tipos muestran el
        nombre de la clase.
      - **Lo que cuesta Valinor:** escribir en el paquete las reglas comunes (`Email`, `Length`, `Range`, `Regex`...)
        como atributos, con un test cada una, porque Valinor no aplica ni avisa de un atributo cuyos tipos no
        coinciden con los de la propiedad (comprobado: `array` en una propiedad `list<string>`); avisarlo en su
        README para quien escriba reglas propias; y cambiar sus mensajes técnicos por unos claros.
      - **Queda por decidir al planificarlo:** si las claves que sobran son un error (lo que hace Valinor) o se
        ignoran; convertir `"30"` a `int` en los formularios (`allowScalarValueCasting()`); qué reglas trae; cómo
        pide una ruta el cuerpo entero como DTO, porque Valinor busca cada parámetro por su nombre y para el cuerpo
        entero hace falta `#[FromBody(asRoot: true)]`; y si un parámetro de ruta que no es del tipo (`/users/abc`
        para un `int`) da `422`, como hace Valinor, o `404` (con `{id:number}` en la ruta ya no llega). El punto de
        extensión en Touch es `ArgumentResolver` (`v1.10.0`). El paquete tiene que convertir el `MappingError` de
        Valinor en una `ValidationException` dentro de `resolve()`: si no, es un `500`.
      El autor creó el repositorio `ericktucto/touch-data` el 2026-12-28, y se publicó
      en Packagist como `v0.1.0` el mismo día. Las decisiones de esa versión y lo que sigue están en el `TODO.md` de
      ese repositorio.
- [ ] Proyecto base (`composer create-project`). Mediano.

### Esperan a otros proyectos

- [ ] Cuando mezzio-session-ext publique los arreglos: quitar de `Persistence` lo que ya no haga falta y subir su
      versión mínima. **Sin ayuda**, cuando se publiquen.

- [ ] Cuando league/route publique el arreglo de [#368](https://github.com/thephpleague/route/issues/368) (rutas
      con el mismo método y path en hosts distintos): quitar `prepareRoutes()` de `Touch\Http\Router` y subir la
      versión mínima de `league/route`. La respuesta a `OPTIONS` de Touch se queda como está. **Sin ayuda**, cuando se
      publique (el autor lleva el arreglo en su fork).

## Hecho

### Fase 1 · `v1.0.3-alpha`: núcleo estable

- El request creado desde globals conserva query params, cookies, archivos y body; `body()` se puede leer varias veces.
- Clockwork deja de exponer `/__clockwork/*` fuera de `local`.
- Router: el middleware por nombre de clase se resuelve con el contenedor, los arrays en `group()` se aplican y las
  clases inválidas fallan al registrarlas.
- Service providers cargan y `boot()` recibe el contenedor; la factory de `TouchStrategy` funciona.
- PHP 8.4: nullables explícitos. El error de config muestra la ruta, también con archivos inexistentes.
- Se eliminó `RouteBuilder`, que estaba roto y no se usaba.
- Tests: de 11 a 37. `composer check` (phpunit, phpcs, php-cs-fixer y psalm) se exige en la CI.
- README con ejemplos verificados y nueva sección de middleware; la clave de config es `views`.
- Herramientas de publicación: `scripts/release.sh` (`composer release -- vX.Y.Z`), workflow `release.yml`
  (GitHub Release y respaldo para Packagist), skill `/release` de Claude Code y `.gitattributes` para que el
  paquete instalado no incluya tests ni configuración de desarrollo.
- Publicada en Packagist como `v1.0.3-alpha`.

### Fase 2 · `v1.0.4-alpha`: núcleo mínimo con plugins

**Objetivo:** que el núcleo quede con contenedor, config y router, y que lo demás se active registrando un provider.

**Terminado cuando:** una API JSON funcione sin Eloquent, Twig ni Clockwork instalados; cada plugin se active con su
provider y tenga sus propios tests; y la CI siga en verde.

#### Decisiones

1. **Providers solo por código**: `$kernel->addProvider(new TwigProvider(), ...)`, en orden, y error si se llama
   después de construir el contenedor. No desde `config.yml`: la config es un servicio del contenedor y se lee
   después de construirlo, mientras que `register()` corre antes; además, una clase en YAML queda fuera de psalm y
   del IDE. Se puede añadir más adelante sin romper nada.
   *Tras `v1.1.1`*: la config ya se lee en `Kernel::build()`, antes de los `register()`, para que la clave
   `definitions` funcione con el contenedor compilado. La primera razón ya no vale, pero la segunda sí, y la decisión
   se mantiene.
2. **Plugins en este repo**, en `src/Plugin/<Nombre>/` (`Touch\Plugin\...`). Sus paquetes van a `suggest` y
   `require-dev`; `conflict` acota las versiones soportadas, y cada provider falla con un mensaje claro si falta su
   paquete (`AbstractServiceProvider::requirePackage()`). Los plugins de desarrollo (Whoops, Clockwork) solo lo
   comprueban en `boot()` y con `debug` activo, porque su paquete suele ir en `require-dev` y falta en producción.
   El núcleo nunca importa `Touch\Plugin\*`, para poder separarlos en paquetes cuando la API se congele.
3. **Clockwork depende de los demás, no al revés.** Twig y Eloquent no conocen Clockwork; `ClockworkProvider`, en
   `boot()`, se engancha a lo que haya en el contenedor. Lo que debe ver todas las peticiones (también 404, 405 y
   500) envuelve el router con `Router::wrap()`; lo que ocurre tras emitir la respuesta va en la interfaz opcional
   `TerminableProvider`.
4. **Entorno y debug son ajustes distintos**, como en Laravel (`APP_ENV` / `APP_DEBUG`) y Symfony (`kernel.debug`).
   `env` elige configuración; `debug` (en `config.yml`, por defecto `true` solo con `env: local`) decide el detalle
   de los errores y si se activan las herramientas de desarrollo. Los errores JSON detallados son del núcleo; Whoops
   y Clockwork son plugins que se registran siempre y se activan solos con `debug`, como Clockwork en Laravel.
   `testing` no activa `debug` por defecto: puede ser un servidor de QA accesible desde fuera.

#### Pasos

Cada paso es un commit con `composer check` en verde. Compatibilidad: quien use Twig o Eloquent tendrá que instalarlos
y registrar su provider; el README tendrá una sección "Actualizar desde v1.0.3-alpha". Versión: `v1.0.4-alpha`.

- [x] 1. `Kernel::addProvider()`, interfaz `TerminableProvider` y ruta del proyecto obligatoria en `Kernel` (antes la
      adivinaba con `debug_backtrace`). Tests.
- [x] 2. `WhoopsProvider`: el más pequeño, valida el patrón.
- [x] 2b. Clave `debug` en la config y manejador de errores JSON en `TouchStrategy`: con `debug`, clase, mensaje,
      archivo, línea y traza; sin él, un 500 genérico (hoy `JsonStrategy` filtra el mensaje de la excepción, también
      en producción, en el cuerpo y en la línea de estado). `WhoopsProvider` pasa a activarse con `debug`.
- [x] 3. `TwigProvider`; `EngineTemplate` se muda al plugin (`Touch\Plugin\Twig`) y Twig se pide al contenedor como
      `Twig\Environment::class` (ya no existe la clave `"twig"`).
- [x] 4. `EloquentProvider`, que además llama a `Model::setConnectionResolver` (antes los modelos no recibían
      conexión). Usa Capsule (`Illuminate\Database\Capsule\Manager`): mysql, pgsql, sqlite y sqlsrv con sus opciones;
      acepta las claves de Touch (`dbname`, `user`, `path`) y las de Laravel; sqlite relativa al proyecto.
- [x] 5. `ClockworkProvider`, que se activa con `debug` en vez de con `env: local`. Nuevo `Router::wrap()` en el
      núcleo: middleware que envuelve todo el router, así Clockwork añade sus cabeceras a la respuesta PSR antes de
      emitirla (antes usaba `header()` tras emitir y sin buffer de salida no llegaban) y registra también 404, 405 y
      500. Web en `/clockwork` servida desde `vendor` (antes `/__clockwork/app`, copiada al proyecto). Vistas de Twig
      y consultas de Eloquent si sus providers están registrados; las consultas usan `illuminate/events` en vez del
      puente casero a `league/event`, que se borró. Clockwork no activa los eventos de modelo.
- [x] 6. `composer.json`: los paquetes de los plugins pasan a `require-dev` y `suggest`, con `conflict` para las
      versiones probadas; fuera `nyholm/psr7`, `league/event` y `symfony/var-dumper` (este último a `suggest`). Los
      tests se dividen en las suites `core` y `plugins`, y un job de CI quita los paquetes de los plugins y corre la
      suite `core`. `requirePackage()` sugiere `--dev` para Whoops y Clockwork. README con la sección "Upgrading from
      v1.0.3-alpha" y descripciones de `.claude/agents/*.md` al día.

Publicada en Packagist como `v1.0.4-alpha`.

### Fase 3 · `v1.0.5-alpha`: features para APIs reales

**Objetivo:** que una API REST real se pueda escribir sin código de pegamento: errores estándar, bodies de cualquier
tipo y validación con 422.

#### Decisiones

1. **Errores en `application/problem+json` (RFC 9457)**, en vez del formato propio de league/route
   (`status_code` / `reason_phrase`). Es el estándar que usan Symfony/API Platform y Spring, y los clientes ya lo
   saben leer. `type` es `about:blank`, `title` la frase estándar del status (la misma de la línea de estado, que deja
   de llevar el mensaje de la excepción) y `detail` el mensaje de las excepciones HTTP cuando aporta algo. Con
   `debug`, el miembro de extensión `exception` lleva clase, mensaje, archivo, línea y traza. El 404 y el 405 del
   router pasan por el mismo manejador, así hay un único sitio que da formato a los errores.
2. **Log de los 500 con PSR-3 o `error_log()`.** Si el contenedor tiene un `Psr\Log\LoggerInterface` (Monolog,
   Sentry...), se usa; si no, `error_log()` de PHP, que en FPM o Docker sale por stderr. Así un 500 siempre deja
   rastro sin configurar nada. Los 4xx no se registran: son errores del cliente. `psr/log` (solo interfaces) entra en
   `require`.
3. **`Request::body()` devuelve un array**, igual para JSON que para formularios, como `getParsedBody()` de PSR-7,
   Laravel y Symfony. Con un objeto, Valitron no puede validar campos anidados (`address.city` lanza un `Error` y
   acaba en 500). Rompe `$request->body()->campo`; `body('campo')` sigue igual.
4. **Errores en HTML, con el plugin HTML**, que aportará su propia estrategia (porque `TouchStrategy` fuerza JSON en
   las respuestas que genera el router). Whoops solo ve los errores de fuera del router (arranque, emisión,
   `terminate`).

#### Pasos

Cada paso es un commit con `composer check` en verde. Los cambios que rompen compatibilidad (formato de errores y
`body()`) van a la sección "Upgrading from v1.0.4-alpha" del README.

- [x] 405 Method Not Allowed: ya funcionaba (league/route genera el status, el JSON y `Allow`); se borró el TODO de
      `Application::run()`. `TouchStrategy` completa `Allow` según el RFC 9110: añade `HEAD` cuando hay `GET`
      (FastRoute responde `HEAD` con la ruta `GET`) y `OPTIONS` en la respuesta automática a `OPTIONS`. Tests de punta
      a punta y sección en el README.
- [x] 1. Errores en problem+json (decisión 1) y log de los 500 (decisión 2). `ThrowableHandler` da formato a todos
      los errores (el 404 y el 405 del router lanzan desde `TouchStrategy`) y registra los 500 en el `LoggerInterface`
      del contenedor o en `ErrorLogLogger` (`error_log()`); `psr/log` entra en `require`.
- [x] 2. Bodies `application/x-www-form-urlencoded` y `multipart/form-data` (también en PUT y PATCH, con
      `request_parse_body()` de PHP 8.4), y `body()` como array (decisión 3). La factory de `ServerRequest` parsea el
      formulario antes de leer `php://input`; `body()` usa el parsed body y, si está vacío, el JSON. Tests de punta a
      punta con el servidor embebido de PHP.
- [x] 3. Validación integrada (sobre Valitron / `ValidRequest`) que responda 422 en problem+json, con los errores de
      cada campo en el miembro `errors`. `Request::validate()` (clase `InputValidator`) devuelve solo los campos con
      reglas y lanza `ValidationException` (pública, también para lanzarla a mano); un array donde la regla espera
      texto es un 422, no un 500. El `*` se expande a los elementos que llegaron (`items.0.price`), porque el de
      Valitron se salta los valores `0`, `''` y `false` de una lista.
- [x] 4. Middleware registrado por alias del contenedor, además de por nombre de clase. El alias se comprueba al
      registrarlo (`Router` llega al contenedor por la estrategia), así que un nombre mal escrito falla ahí y no en la
      primera petición; el error dice qué nombre era.
- [x] 5. Responder 400 cuando Guzzle rechaza la petición al crearla (p. ej. una cabecera con un byte de control). La
      excepción salía de `Application::create()`, fuera del router: 500 vacío y el valor de la cabecera en el log de
      PHP. Ahora la factory entrega una petición mínima con el atributo `Request::REJECTION` y el router responde 400.

Publicada en Packagist como `v1.0.5-alpha`.

### Primera estable · `v1.1.0`: API pública congelada

**Objetivo:** una versión estable con la API pública marcada, documentada y vigilada por tests, sobre dependencias
con soporte.

#### Decisiones

1. **La primera estable es `v1.1.0`.** Para Composer, una `v1.0.0` quedaría por debajo de las alphas `v1.0.N-alpha`;
   `v1.1.0` es mayor que todas y marca que, desde la última alpha, hay cambios que rompen compatibilidad (en
   "Upgrading from v1.0.5-alpha" del README).
2. **Clases `final` salvo los puntos de extensión.** Quitar `final` en una 1.x no rompe nada; ponerlo después
   exigiría una 2.0. Siguen heredables `AbstractServiceProvider`, `Route` y las excepciones.
3. **`ValidRequest` se borra y las excepciones de config se renombran** antes de congelar la API, sin alias.

#### Calidad

- [x] Congelar la API pública antes de la primera estable. Todas las clases, interfaces y traits de `src` llevan
      `@api` o `@internal` en el docblock (y son internos `Application::__construct()`, `Kernel::build()` y
      `Request::REJECTION`). `PublicApiTest` lo vigila leyendo el código, sin cargar las clases: fija la lista de
      clases `@api` y la contrasta con la tabla del README, y exige que toda clase concreta sea `final` salvo las
      cuatro excepciones (lo `protected` propio pasa a `private`). Se borró el trait `ValidRequest`, que reemplazan
      `Request::validate()` e `InputValidator`; `BadStructBasicConfig` y `NotExistsConfig` son ahora
      `InvalidConfigException` y `ConfigNotFoundException`, sin alias. `Kernel::getContainer()` y una `Application`
      hecha con `new` lanzan `LogicException`. El README tiene la sección "Public API and versioning".
- [x] Subir psalm de `errorLevel="7"` al 4, sin baseline ni supresiones: se arreglaron los 6 errores (retorno de
      `Application::config()`, contenedor de `Core\Factories\Config` tipado como `DI\Container`, `addDataSource()` de
      Clockwork y tipo de las claves de `DatabaseConfig`) y quedan 6 avisos de nivel info.
- [x] Hallazgos de la auditoría de seguridad. El workflow de publicación se parte en dos jobs: `check`, que ejecuta
      el código de las dependencias con permisos de solo lectura y sin dejar el token en `.git/config`, y `release`,
      que escribe pero no ejecuta nada del repositorio. Las acciones de los dos workflows se fijan a SHA y `tests.yml`
      queda con permisos de solo lectura. El log por defecto (`ErrorLogLogger`) escribe un registro por línea, con los
      saltos de línea y los caracteres de control escapados, para que un cliente no pueda falsificar líneas.
- [x] `Response::json()` respondía `200` con el cuerpo vacío cuando `json_encode()` fallaba (un `NAN`, UTF-8 inválido):
      ahora usa `JSON_THROW_ON_ERROR` y lanza `JsonException`, que acaba en un `500` registrado.
- [x] Regla de tags `v*` en GitHub (ruleset "release tags"): solo el rol admin puede crear, mover o borrar esos
      tags, porque Packagist importa cualquier tag `v*`, pase o no el workflow.

#### Dependencias

- [x] Pasar `illuminate/database` e `illuminate/events` de la 10 a `^12.0 || ^13.0`. La 10 ya no recibe parches y
      Composer no la instala, porque su `nesbot/carbon` 2 tiene avisos de seguridad: la CI dejó de instalar las
      dependencias y el plugin de Eloquent de `v1.0.4-alpha` no se puede instalar.
- [x] Pasar `symfony/yaml` de la 6 a `^7.4 || ^8.1`. No es `^7.0 || ^8.0` porque la 7.0–7.3 y la 8.0 tienen avisos de
      seguridad sin parche y Composer no las instala. Sin cambios en `src`: solo `Noodlehaus\Config` lo usa.
- [x] Pasar `psr/http-message` a `^2.0`, junto con `league/route` a `^7.0` (la 5 no tiene soporte y la 6 lo pierde en
      diciembre de 2026). league/route 7.0.0 tiene dos fallos que se arreglan en `Touch\Http\Router`:
      `prepareRoutes()` registra también las rutas cuyo host, esquema o puerto no cumple la petición (dos rutas con el
      mismo método y path en hosts distintos fallaban en todas las peticiones) y las rutas `OPTIONS` automáticas se
      crean sin estrategia (toda respuesta a `OPTIONS` daba 500). Estas últimas, que además chocaban entre sí y con las
      del usuario (también en la 5), ya no se registran: `Router` contesta `OPTIONS` al despachar, con los métodos de
      las rutas que cumplen el path. El emisor propio (`Touch\Http\ResponseEmitter`) sustituyó a `lune/http-emitter`, y
      no a `laminas/laminas-httphandlerrunner`, porque con ese un `echo` o `dump()` en una ruta acababa en 500.

Publicada en Packagist como `v1.1.0`.

### `v1.1.1`: mantenimiento

- [x] `actions/checkout` pasa de v4.4.0 a v7.0.1 y `actions/cache` de v4.3.0 a v6.1.0, fijadas a SHA. Las dos usan
      Node 24, así que GitHub deja de avisar de que Node 20 está obsoleto (`setup-php` 2.41.0 ya lo usaba). Las
      versiones mayores no cambian nada aquí: checkout v6 guarda las credenciales en un archivo aparte (los workflows
      usan `persist-credentials: false`), checkout v7 bloquea el checkout de PRs de forks en `pull_request_target` y
      `workflow_run` (no se usan) y cache v6 solo migra a ESM. No afecta al paquete: los workflows no se publican.
- [x] Contenedor compilado de PHP-DI (`$kernel->getBuilder()->enableCompilation()`). Fallaba siempre con "Cannot
      compile closures which use $this": en el núcleo por la entrada `path` de `Kernel`, que pasa a ser un valor, y en
      Twig y Clockwork porque sus closures leían `$this->options`. Ahora usan factories internas
      (`EnvironmentFactory`, `ClockworkFactory`) que reciben las opciones con `->parameter()`, como las del núcleo.
      Tests en las dos suites, con uno de punta a punta en el servidor embebido: la primera petición escribe el
      archivo compilado y la segunda lo carga. Cada test usa su propio nombre de clase, porque PHP-DI no vuelve a
      cargar una clase compilada que ya existe en el proceso. README con la sección "Compiled container".

Publicada en Packagist como `v1.1.1`.

### `v1.2.0`: tipos de `Request` y `definitions` compiladas

- [x] Psalm al nivel 3. Daba 4 errores en `Core\Factories\ServerRequest` porque los `with*()` que `Request` hereda de
      Guzzle declaran interfaces de PSR-7, y al encadenarlos el tipo Touch se perdía: también para el IDE y para el
      usuario, que dejaba de ver `body()` o `validate()` tras un `withAttribute()`. Ahora `Request` sobrescribe los 14
      con retorno `static`, sin cambiar lo que hacen ni los nombres de sus parámetros (son los de Guzzle, así que los
      argumentos con nombre siguen igual). PSR-7 y Guzzle llaman distinto al primer parámetro de `withAttribute()`,
      `withoutAttribute()` y los tres de cabeceras, y psalm da `ParamNameMismatch` con cualquier nombre: es la única
      supresión del proyecto, en esos cinco métodos. Un test de reflexión exige `static` en todo `with*()`, también en
      los que Guzzle añada.
- [x] Avisados los fallos de league/route 7.0.0 en sus issues #368 y #369, con un script que reproduce cada uno
      (comprobados en 5.1.2, 6.2.0 y 7.0.0).
- [x] La clave `definitions` de `config.yml` funciona con el contenedor compilado. Antes, `Config::create()` añadía
      sus archivos con `$container->set()` al cargarse la config, y un contenedor compilado lo rechaza con
      `LogicException`. Ahora `Kernel::build()` lee `config.yml` una sola vez, antes de construir el contenedor, y
      añade al builder, por este orden, los `register()` de los providers, los archivos de `definitions` (que siguen
      ganando a todo) y `'config'`, para que nada la reemplace. Mismos errores y mensajes en `Application::create()`, y
      dos nuevos: un archivo de `definitions` que no devuelve un array (antes, un aviso de PHP y se ignoraba) y un
      `Kernel` construido dos veces. La clave `definitions`, que no estaba documentada, entra en el README.

Publicada en Packagist como `v1.2.0`.

### Fase 4 · `v1.3.0`: páginas HTML con sesiones

**Objetivo:** que una aplicación con páginas Twig y formularios se pueda escribir sin código de pegamento: errores en
HTML para el navegador, sesiones, mensajes flash y protección CSRF.

**Terminado cuando:** en una misma aplicación un navegador vea los 404 y 500 como páginas HTML y un cliente de la API
como problem+json; un login regenere el id de la sesión, un mensaje flash sobreviva al redirect y un POST sin token
CSRF dé 403; una aplicación 1.x que no active nada nuevo responda igual que con `v1.2.0`; y `composer check` siga en
verde, con tests de punta a punta en el servidor embebido de PHP.

#### Decisiones

1. **El formato del error se elige con la cabecera `Accept`.** Revisa la decisión 4 de la Fase 3: `TouchStrategy`
   solo fuerza JSON en los errores (una ruta que devuelve `Response::html()` ya responde HTML, porque league/route
   solo pone `application/json` si falta `content-type`), así que no hace falta otra estrategia. Un error sale en HTML
   solo si el cliente pide `text/html` de forma explícita y con más peso que JSON, como hace un navegador; con `*/*`
   (`fetch()`, curl), sin cabecera o con empate sigue en problem+json. Así una aplicación con páginas y `/api` funciona
   sin configurar nada, y la API siempre recibe JSON. Las respuestas de error llevan `Vary: Accept` cuando hay páginas
   HTML. Es lo que hacen Laravel (`expectsJson()`) y Symfony (el formato de la petición), pero con JSON por defecto,
   porque Touch es API-first.
2. **El plugin HTML es el de Twig.** El núcleo define una interfaz `@api` para dibujar un error en HTML y la usa si
   está en el contenedor, como el `LoggerInterface` de la decisión 2 de la Fase 3; sin ella, todo sigue en JSON.
   `TwigProvider` la registra con `errorPages: true`. Es opcional porque activarla siempre cambiaría lo que ven en el
   navegador las aplicaciones 1.x. Whoops sigue viendo solo los errores de fuera del router.
3. **Sesiones con Mezzio** (`mezzio/mezzio-session`, `mezzio/mezzio-session-ext` y `mezzio/mezzio-flash`) en vez de
   escribirlas: es código de seguridad, y lo mantiene Laminas (PHP 8.3 a 8.6, PSR-15). Usa el motor nativo de PHP, que
   guarda los datos donde diga `session.save_handler` (archivos, Redis...) y bloquea la sesión, así que dos peticiones
   a la vez no se pisan; la cookie va en la respuesta PSR-7, sin `header()`. Descartados: `psr7-sessions/storageless`
   (los datos van en un JWT firmado pero no cifrado, que el usuario puede leer, y su última versión ya no admite
   PHP 8.4), `aura/session` (usa `$_COOKIE` y `setcookie()`, no PSR-7) y `odan/session` (un solo mantenedor). El código
   de la aplicación ve los tipos de Mezzio (`Mezzio\Session\SessionInterface`), como ve los de Twig o Eloquent.
4. **La sesión se abre solo cuando se usa.** `SessionProvider` envuelve el router con `Router::wrap()` y Mezzio la abre
   en el primer `get()` o `set()` (`LazySession`): una ruta de la API que no la toca no abre sesión ni recibe cookie.
   Llega como atributo del request, así que el núcleo no conoce el plugin. La cookie sale con `HttpOnly` y
   `SameSite=Lax`: Mezzio los toma de `php.ini`, que por defecto no los pone.
5. **CSRF propio, sobre la sesión de Mezzio.** Los tokens de `mezzio/mezzio-csrf` son de un solo uso y cada uno nuevo
   invalida el anterior: dos formularios en la misma página, o dos pestañas, darían error. Touch guarda un token por
   sesión, lo compara con `hash_equals()` y lo renueva cuando la sesión se regenera (al iniciar sesión). Es un
   middleware que se pone en los grupos con formularios, no global: una API con POST y sin sesión no lo necesita.

Fuera de la fase: redirigir con los errores de validación y el input viejo, Whoops dentro del router, las sesiones en
Clockwork y guardar la sesión en una caché PSR-6 (`mezzio/mezzio-session-cache`, que se puede añadir como opción).

#### Pasos

Cada paso es un commit con `composer check` en verde, y añade sus clases `@api` a la tabla del README y a
`PublicApiTest`, que lo exige. Versión: `v1.3.0`, porque nada rompe compatibilidad.

- [x] 1. Núcleo: errores en HTML (decisiones 1 y 2). La interfaz `Touch\Http\HtmlErrorRenderer` recibe el request, la
      respuesta con su status y sus cabeceras, los miembros del problem (`errors` como array y, con `debug`,
      `exception`) y la excepción. `TouchStrategy` la toma del contenedor (un parámetro opcional al final del
      constructor, compatible) y `AcceptHeader` elige con los pesos `q` de `Accept`. Si la interfaz lanza, se responde
      problem+json en una respuesta nueva (el cuerpo que tocó es un stream compartido) y se registra, también en un
      4xx. El `Content-Type` de una excepción HTTP no pasa a la página, y la petición que Guzzle rechaza conserva
      `Accept`, para que su 400 también salga en HTML. Tests: un navegador recibe HTML; `*/*`, `application/json`,
      sin `Accept` o con empate, JSON; sin la interfaz no cambia nada.
- [x] 2. Twig: páginas de error con `TwigProvider(errorPages: true)`, también con el contenedor compilado. Busca
      `errors/<status>.twig`, luego `errors/error.twig` y, si no hay ninguna, una plantilla de Touch. Reciben `status`,
      `title`, `detail`, `errors` y, solo en un 500 con `debug`, `exception`, siempre definidas (`strict_variables`).
      El renderer (`ErrorPages`) pide `Twig\Environment` al pintar y no al construirse, porque se construye en cada
      petición y un directorio de vistas que no existe tumbaría también las que no tienen error. La plantilla de
      Touch se carga con `createTemplate()`, sin tocar el loader de la aplicación, y escapa cada variable con `e`
      aunque la aplicación desactive `autoescape`. Tests en la suite `plugins` y de punta a punta: 404 y 500 pedidos
      por un navegador y por curl.
- [x] 3. `Response::redirect()` en el núcleo y plugin de sesiones (decisiones 3 y 4). Paquetes de Mezzio en
      `require-dev`, `suggest` y `conflict`, y fuera del job "Core without plugins" de la CI. `SessionProvider` acepta
      las opciones de `PhpSessionPersistence` (nombre, duración, path, dominio, `secure`, `samesite`, caché,
      `non_locking`), con `HttpOnly`, `SameSite=Lax` y `Secure` en https por defecto, y las valida al crear la
      aplicación (`SameSite=None` exige `Secure`). Activa `session.use_strict_mode` y envuelve el router con la sesión y
      los mensajes flash, que llegan como atributos del request. Un flash caduca con la siguiente petición que usa la
      sesión, y una página que la usa lleva las cabeceras de caché (`nocache`) aunque no cambie. Con
      mezzio-session-ext 1.22 hubo que arreglar en Touch (`Persistence`):
      - Un id que el servidor no conoce: sin strict mode se aceptaba (fijación de sesión), y con él PHP lo cambiaba
        pero Mezzio devolvía el de la cookie, así que la sesión no se guardaba nunca.
      - Mezzio deja el strict mode apagado tras regenerar el id; con `non_locking`, el id de antes de un login o un
        logout conservaba sus datos.
      - `FlashMessageMiddleware` y `persistSession()` abrían la sesión de rutas que no la usan.
      - En un proceso de larga vida, una petición sin cookie leía el `$_SESSION` de la anterior.
      - Si la salida ya empezó (un `echo` o `dump()` sin `output_buffering`), o PHP no puede abrir o guardar la sesión
        (un `save_path` sin permisos), PHP solo avisa y los datos se pierden: Touch responde 500 con el motivo.
      Tests de punta a punta, porque en PHPUnit su propia salida cuenta como cabeceras enviadas.
- [x] 4. CSRF (decisión 5): `CsrfMiddleware` pide el token en todo método salvo GET, HEAD, OPTIONS y TRACE (cabecera
      `X-CSRF-Token` o campo `_token`) y responde 403, en HTML o JSON según la decisión 1. `CsrfToken`, atributo de
      cada petición, guarda uno por sesión, lo compara con `hash_equals()` y lo cambia cuando la sesión se regenera
      (también en la página que pinta la propia petición del login). Funciones `csrf_token()` y `csrf_field()` en Twig
      con `TwigProvider`: el plugin de sesiones las registra en `TwigProvider::EXTENSIONS` (`@internal`), que el de
      Twig añade al crear el `Environment`, así no se construye en cada petición ni hace falta Twig instalado. Tests:
      sin token, con uno malo, en el campo y en la cabecera, GET sin token, dos formularios con el mismo token y el
      token de antes de `regenerate()`, que ya no vale, también con `non_locking`.
- [x] 5. README (páginas de error en la sección de Twig, sección "Sessions" con CSRF, tabla de plugins,
      `Response::redirect()` y el aviso de `output_buffering`), descripción de `composer.json` y lista de plugins de
      `.claude/agents/*.md`. Publicar `v1.3.0`.

Publicada en Packagist como `v1.3.0`.

### `v1.3.1`: Twig 3.32.1 y sesiones sin Twig en la CI

- [x] Subir el mínimo de `twig/twig` a `^3.32.1` en `require-dev`, `suggest` y `conflict` (`<3.32.1 || >=4.0`):
      `composer audit` marca 4 vulnerabilidades en las anteriores (publicadas el 2026-12-21; dos sobre el
      `autoescape` de `embed` y de las macros, dos sobre el sandbox). Antes Touch aceptaba cualquier `^3.0`. También
      actualizado en el entorno local (`composer update twig/twig`; `composer.lock` no está en git). README: la
      versión mínima y `composer update ericktucto/touch twig/twig` si Composer no deja actualizar Touch.
- [x] Test en la CI del plugin de sesiones sin Twig instalado: `SessionProvider::register()` solo añade `CsrfExtension`
      a `TwigProvider::EXTENSIONS` si existe `Twig\Environment`, y esa rama no la cubre ningún test (en la suite Twig
      siempre está). Job "Sessions without Twig": quita `twig/twig`, pasa `tests/Plugin/Session` sin el grupo `twig`
      (los 3 tests que usan Twig) y el test del contenedor compilado con sesiones, el único que falla si se quita la
      comprobación (al compilar lee `CsrfExtension`, que hereda de una clase de Twig).

Publicada en Packagist como `v1.3.1`.

### `v1.3.2`: funciones CSRF de Twig sin token

- [x] `csrf_field()` y `csrf_token()` lanzaban `LogicException` sin el token de una petición: en la página de error de
      una sesión que no se pudo guardar (se pinta cuando la sesión ya se cerró) o de un wrapper registrado antes que
      `SessionProvider`. La página no se pintaba y Touch respondía problem+json, también con un layout que las usa en
      todas las páginas. Ahora dan `''`: la página se pinta y un formulario sin token recibe el 403 de
      `CsrfMiddleware`. Si PHP no puede abrir la sesión siguen fallando, como todo lo que la usa (la página de error
      cae a problem+json y queda en el log): tragarse ese error escondería la sesión rota. Tests: las funciones fuera
      de una petición y, de punta a punta, la página de error de una sesión que no se pudo guardar. README: que un
      layout con ellas abre una sesión en cada página, también en un `404`.

Publicada en Packagist como `v1.3.2`.

### Fase 5 · `v1.4.0`: formularios HTML

**Objetivo:** que un formulario HTML con datos que no valen vuelva a mostrarse con los errores de cada campo y lo que
el usuario escribió, sin código de pegamento en cada controlador.

**Terminado cuando:** en una ruta que lo pida, un POST del navegador que no pasa `$request->validate()` redirija con
`303` al formulario y este muestre los errores y los valores enviados (salvo las contraseñas), que desaparecen en la
petición siguiente; un `fetch()` que pide JSON a esa misma ruta, y cualquier ruta que no lo pida, sigan recibiendo el
`422` en problem+json como en `v1.3.2`; y `composer check` siga en verde, con tests de punta a punta en el servidor
embebido de PHP.

#### Decisiones

1. **Es parte de lo HTML de Touch, no del núcleo.** Touch es API-first: el núcleo no cambia y el `422` en
   problem+json sigue siendo la respuesta a un `ValidationException`. La redirección vive en el plugin de sesiones,
   porque guarda los errores y los valores en el flash (decisión 3 de la Fase 4); sin `SessionProvider`, el
   middleware lanza `LogicException`, como `CsrfMiddleware`.
2. **Solo donde se pida.** Un middleware `@api` que se pone en las rutas o grupos con formularios, como
   `CsrfMiddleware` (decisión 5 de la Fase 4); no es global. Solo actúa cuando el cliente prefiere HTML, con la misma
   regla de `Accept` de la decisión 1 de la Fase 4, y en métodos que no son seguros: un `fetch()` que pide JSON recibe
   su `422`, y un GET que no valida (un buscador) también, porque redirigirlo a sí mismo sería un bucle.
3. **Vuelve a la misma URL del POST, con GET.** Es predecible y no puede llevar a otro sitio, como sí podría la
   cabecera `Referer`, que además puede faltar. La redirección es solo al path y la query, sin host. Para un
   formulario que se muestra en otra URL (`GET /users/create` y `POST /users`), el middleware acepta un path propio,
   que tiene que ser local (empieza por `/` y no por `//`); si no, `InvalidArgumentException` al crearlo.
4. **Guarda todo lo enviado salvo lo sensible.** Quedan fuera `_token` y los campos cuyo nombre contiene `password`,
   en cualquier nivel (`password`, `password_confirmation`, `user[current_password]`): una contraseña no debe quedar
   en la sesión ni volver a pintarse. Se pueden añadir otros nombres. Los archivos no se guardan (no están en el
   body).
5. **Se leen como el token CSRF.** Un objeto `@api` como atributo de cada petición, con `old()` (con valor por
   defecto y notación `a.b` para los campos anidados) y `errors()` (de un campo, o todos), y las funciones de Twig
   `old()` y `errors()` con `TwigProvider`, registradas igual que `csrf_field()` (`TwigProvider::EXTENSIONS`). Lee el
   flash solo cuando se usa, así que una página que no los pide no abre la sesión. Lo que devuelve `old()` es lo que
   mandó el usuario: Twig lo escapa, y el README avisa de escaparlo sin Twig.

Nombres provisionales: `FormMiddleware` y `PreviousForm`.

Fuera de la fase: volver a la página anterior (`Referer` o la URL anterior guardada en la sesión), redirigir a una
ruta con nombre, el mensaje opcional de `ValidationException` (`detail`) y los formularios de varios pasos.

#### Pasos

- [x] 1. `FormMiddleware` y `PreviousForm` en el plugin de sesiones (decisiones 1 a 5). Con un `ValidationException`,
      un cliente que prefiere HTML y un método que no es seguro, guarda los errores y los valores (sin `_token`, sin lo
      que contiene `password` y sin `$except`, en cualquier nivel) y responde `303` a la misma path+query o a `$to`; si
      no, la excepción sigue y responde `422`. El destino nunca lleva host: el path de la petición se normaliza a una
      sola `/` (`//evil.com/x` → `/evil.com/x`) y `$to` tiene que ser local. El formulario va en su propio contenedor
      de flash (clave de sesión `_touch_form`), así que no sale en el `getFlashes()` de la aplicación, y caduca con él.
      `remember()` sustituye el UTF-8 inválido: la sesión de Mezzio pasa lo que guarda por JSON, y un byte inválido
      habría borrado el contenedor entero. Tests en proceso y de punta a punta (POST → 303 → GET con errores y
      valores → GET siguiente sin ellos; `fetch()` con JSON → 422; una ruta que no falla no abre la sesión), contenedor
      compilado y sin Twig. Para el README del paso 3: `old('address.city')` es el campo `name="address[city]"` (PHP
      convierte en `_` los puntos de los nombres), una petición intermedia que use la sesión consume el formulario, el
      body entero va a la sesión sin límite de tamaño, `pin` o `cvv` van en `$except` y con `$to` no se conserva la
      query del POST.
- [x] 2. Funciones `old()` y `errors()` de Twig, en la misma extensión que las de CSRF (`FormExtension`, antes
      `CsrfExtension`) y con el mismo holder (`RequestHolder`, antes `CsrfTokenHolder`, que guarda el token y el
      `PreviousForm` de la petición). Sin una petición, `old()` da su default y `errors()` da `[]`. No son `is_safe`:
      Twig escapa lo que mandó el usuario. Tests: fuera de una petición en los dos órdenes de providers, de punta a
      punta con una plantilla (un nombre `<b>Ana</b>` sale escapado y la contraseña no aparece), contenedor compilado
      y el job "Sessions without Twig".
- [x] 3. README (subsección "Forms" en "Sessions", después de "CSRF protection", con las notas del paso 1, y la
      tabla `@api`) y `.claude/agents/*.md` (formularios en el plugin de sesiones y en lo que revisa el reviewer).
      Publicar `v1.4.0`.

Publicada en Packagist como `v1.4.0`.

### `v1.5.0`: las sesiones en Clockwork

**Objetivo:** que el panel de Clockwork muestre la sesión de cada petición tal como quedó, qué cambió, sus mensajes
flash y el formulario de la Fase 5, en cualquier orden de los providers.

**Terminado cuando:** con `ClockworkProvider` y `SessionProvider` registrados en cualquier orden, el panel de un login
muestre los datos de la sesión al final de la petición, `user_id` como añadido, la sesión regenerada con su id nuevo y
el mensaje flash para la petición siguiente; una ruta que no usa la sesión no la abra y salga como no abierta; sin
Clockwork o sin `debug`, el plugin de sesiones no haga trabajo de más; y `composer check` siga en verde, con tests de
punta a punta en el servidor embebido de PHP.

#### Decisiones

1. **Clockwork envuelve por fuera de todo.** Hoy lo que ve depende del orden de los providers (`wrap()` pone el primero
   por fuera). Con `SessionProvider` antes, Clockwork guarda la petición antes de que se guarde la sesión: la ve como
   estaba al empezar, y si guardarla falla registra un `200` en vez del `500` (comprobado). `Router::wrap()` acepta
   `outermost: true`, que lo pone por fuera de los que ya están; es un parámetro opcional, así que no rompe nada.
   `ClockworkProvider` lo usa con su middleware, que así mide también la sesión.
2. **El plugin de sesiones no conoce Clockwork** (decisión 3 de la Fase 2). Expone un punto `@internal` donde Clockwork
   se suscribe: al terminar cada petición recibe un resumen con la sesión ya guardada. Lleva los datos al empezar y al
   final sin las claves internas, el id, si se abrió, se regeneró o no se pudo guardar, los mensajes flash y el
   formulario. Sin suscriptor no hace nada: ni copia los datos ni lee el flash. Una ruta que lanza no impide guardar:
   el router la convierte en un `500` dentro del middleware de sesiones, que guarda lo que haya, como Laravel y
   Symfony. Solo se pierde lo de una sesión que no se pudo abrir o guardar.
3. **No abre la sesión.** Si la ruta no la usó, el panel dice que no se abrió; Clockwork no la lee por su cuenta.
   Reemplaza lo que el `PhpDataSource` de Clockwork lee de `$_SESSION`, que en un proceso de larga vida puede ser el de
   la petición anterior.
4. **Cada cosa en su sitio.** La sección "Session" de la pestaña Request muestra solo los datos de la aplicación al
   final de la petición, sin las claves internas de Mezzio y Touch (los flash, `_csrf_token` y `_touch_form`). Una
   pestaña propia, "Session", lleva:
   - El estado: abierta, id completo, regenerada, guardada (o sin nada que guardar, o no guardada por un fallo) y
     `non_locking`.
   - Los cambios de la petición: `+` añadida, `~` cambiada (antes y después) y `-` borrada.
   - Los mensajes flash de esta petición y los que quedan para la siguiente.
   - El formulario anterior (errores y valores) y el que queda para la siguiente.
5. **El id va completo.** Clockwork solo se activa con `debug`, que no va en producción, y su sección Cookies ya lo
   muestra. Las claves con `pass` se ocultan como hace Clockwork, pero sin distinguir mayúsculas y en cualquier nivel.
   El token CSRF no se muestra.

Fuera: mostrar el token CSRF, las sesiones que no son del plugin de Touch y la caché PSR-6 (está en "Más adelante").

#### Pasos

Cada paso es un commit con `composer check` en verde. Versión: `v1.5.0`, porque `Router::wrap()` gana un parámetro y
nada rompe compatibilidad.

- [x] 1. Núcleo y Clockwork (decisión 1): `Router::wrap($middleware, outermost: true)`. Con dos, el último que se
      añade queda por fuera. El middleware de Clockwork lo usa; `ApplicationDataSource` sigue con `wrap()` normal,
      cerca de la ruta. Tests: el orden de los wrappers con y sin `outermost`; de punta a punta, con `SessionProvider`
      antes y después, Clockwork registra el `500` de una sesión que no se pudo guardar. README: `outermost` en la
      sección de `wrap()`.
- [x] 2. Plugin de sesiones (decisiones 2 y 3), sin Clockwork: el punto de suscripción y el resumen. Los datos al
      empezar se copian cuando Mezzio abre la sesión (`Persistence::initializeSessionFromRequest()`), y el resto
      después de guardarla: el id nuevo si se regeneró, los flash ya envejecidos y el formulario. Tests: un login, una
      ruta sin sesión (no la abre ni lee el flash), un logout que la vacía, una ruta que lanza (se guarda igual), una
      sesión que no se pudo guardar, `non_locking`, sin suscriptor no copia nada, y el contenedor compilado.
- [x] 3. Clockwork (decisiones 3 a 5): `SessionDataSource`, que `ClockworkProvider` engancha en `boot()` si el
      plugin de sesiones está en el contenedor, como Twig y Eloquent, salvo con Clockwork desactivado (`enable`). Olvida
      el resumen al resolverlo y al empezar cada petición (es también un wrapper `outermost`), para que el de una
      petición que Clockwork no guardó no salga en la siguiente. Una sesión que no se pudo abrir sale como tal, no como
      una ruta que no la usa. Tests de punta a punta leyendo lo que guardó Clockwork, con los dos órdenes de providers:
      un login, la petición siguiente, una ruta sin sesión, un logout, las contraseñas ocultas, el formulario y una
      sesión que no se pudo abrir o guardar. README (sección Clockwork) y publicar `v1.5.0`.

Publicada en Packagist como `v1.5.0`.

### `v1.5.1`: contraseñas ocultas en lo que guarda Clockwork

- [x] Clockwork guardaba en sus archivos contraseñas en claro: su `removePasswords()` solo mira el primer nivel y
      distingue mayúsculas (`user[password]` y `Password` pasaban), la query quedaba entera en la URI y la URL, y el
      cuerpo crudo de un formulario (`requestData`) se guardaba tal cual, `email=a&password=secreto`. Ahora
      `ClockworkProvider` envuelve el almacenamiento de Clockwork (`PasswordHidingStorage`), que antes de guardar
      cambia por `*removed*` el valor de toda clave que contiene `pass`, sin distinguir mayúsculas y en cualquier
      nivel, en la query (también en la URI y la URL), el body, las cookies y la sesión. Va en el almacenamiento y no en
      un data source porque Clockwork añade el de PSR-7 en cada petición, después de los de Touch. Un body urlencoded
      se guarda parseado; otro que no es JSON (texto, XML, multipart, o un formulario sin `Content-Type`) se sustituye
      entero si contiene `pass`. Las cabeceras (`Authorization`, `Cookie`), las consultas, los modelos de Eloquent y
      `clock()` quedan como están: Clockwork solo va con `debug`, como el id de sesión que ya muestra. La regla es la
      misma que la de la pestaña de sesiones (`PasswordFilter`). Tests en proceso y de punta a punta: formulario por
      POST y PUT, JSON anidado, sin `Content-Type`, multipart mal formado y texto.

Publicada en Packagist como `v1.5.1`.

### `v1.6.0`: Whoops dentro del router

**Objetivo:** que con `WhoopsProvider` y `debug` un `500` de una ruta se vea en el navegador con la página de Whoops
(traza navegable, código y datos de la petición), sin cambiar lo que reciben la API ni las páginas que diseña la
aplicación.

**Terminado cuando:** con `debug` y `WhoopsProvider`, un navegador vea la página de Whoops en un `500` de una ruta, con
o sin `TwigProvider(errorPages: true)`; un `fetch()` o curl sigan recibiendo problem+json con el miembro `exception`;
un `404`, `403`, `405` o `422` salgan como hoy (la página de Twig o JSON); sin `debug`, o sin Whoops, todo responda
igual que en `v1.5.1`; las claves con `pass` no se vean en la página de Whoops; y `composer check` siga en verde, con
tests de punta a punta en el servidor embebido de PHP.

#### Decisiones

1. **Solo los `500`.** Son los bugs. Los `404`, `403` (CSRF), `405` y `422` son respuestas que diseña la aplicación y
   en desarrollo se ven como las verá el usuario: su página de Twig o la redirección del formulario.
2. **Whoops gana a la página de Twig en los `500` con `debug`.** La página de Touch muestra la traza como texto;
   Whoops, navegable. Twig sigue con los 4xx y, sin `debug`, con todo. Para ver la página `500` de la aplicación en
   desarrollo, `debug: false`.
3. **Los clientes JSON no cambian.** Siguen con problem+json y el miembro `exception` (decisión 1 de la Fase 3), no con
   el JSON propio de Whoops: la API responde igual con o sin el plugin.
4. **El núcleo no conoce Whoops.** Define una interfaz `@internal` para dibujar una excepción para el desarrollador,
   que `ThrowableHandler` usa si está en el contenedor, solo con `debug`, en un `500` y con un cliente que prefiere
   HTML (la misma regla de `Accept` de la decisión 1 de la Fase 4), antes que `HtmlErrorRenderer`. Si falla, se
   registra y el error sigue su camino de siempre (la página de Twig o JSON). Es `@internal` y no `@api` para no
   congelarla todavía; los plugins de Touch la pueden usar.
5. **Usa el `Whoops\Run` del contenedor**, el mismo que maneja los errores de fuera del router, para que los handlers
   que añade la aplicación vean también los de las rutas. Mientras dibuja la página no escribe la salida, no termina
   el proceso ni cambia el status de PHP: la página va en la respuesta PSR-7.
6. **Las claves con `pass` no se ven en la página**, con la misma regla de Clockwork (`v1.5.1`): en `$_GET`, `$_POST`,
   `$_COOKIE`, `$_SESSION`, `$_SERVER` y `$_ENV`, también en los errores de fuera del router. Whoops solo puede
   ocultar claves de primer nivel, así que un array que lleva una clave con `pass` en cualquier nivel se oculta
   entero. También los parámetros con `pass` en los valores de `$_SERVER` (la query, la URI, la cookie, el referer) y
   un `Authorization: Basic`, que lleva la contraseña en base64 (Whoops ya oculta `PHP_AUTH_PW`, que es la misma).
7. **Los warnings y notices se quedan como `500` con `debug`, las deprecations no, y se documenta.** Whoops, al
   registrarse, convierte en excepción todo error de PHP, así que con `debug` un warning en una ruta es un `500`, y sin
   `debug` solo queda en el log. Es lo que hace Symfony en `debug`, y ayuda a verlos mientras se desarrolla. Las
   deprecations (`E_DEPRECATED`, `E_USER_DEPRECATED`) siguen el camino normal de PHP, el log, como en Symfony y
   Laravel: con PHP 8.5, una de una librería tumbaría la página.

Fuera: la página de Whoops en los 4xx, su JSON, y una ruta para ver las páginas de error de la aplicación con `debug`.

#### Pasos

Versión: `v1.6.0`, porque nada rompe compatibilidad y Whoops ve más errores.

- [x] 1. Núcleo (decisión 4): la interfaz `Touch\Http\DebugErrorPage` y su uso en `ThrowableHandler`, con
      `TouchStrategy` (un parámetro opcional al final) y su factory, que solo la pide al contenedor con `debug`: sin él,
      la definición de Whoops existe pero `filp/whoops` puede no estar instalado. Lleva `Vary: Accept` siempre que la
      respuesta dependa de `Accept`. Tests en la suite `core` con una implementación falsa: `500` con navegador y
      `debug` (la usa), sin `debug`, con JSON, en un 4xx (no la usa), con y sin `HtmlErrorRenderer`, y una que lanza
      (se registra y responde la de siempre).
- [x] 2. Plugin de Whoops (decisiones 1 a 3 y 5 a 7): `WhoopsErrorPage` dibuja con el `Run` del contenedor, que pide al
      dibujar y no al construirse (Session y Clockwork construyen el router en su `boot()`), sin escribir la salida,
      terminar ni cambiar el status, y lo deja como estaba en un `finally`. `PasswordHidingPageHandler` oculta las
      claves con `pass` en una copia de sí mismo, para que en un proceso de larga vida no se acumulen. El `Run` usa un
      `SystemFacade` propio que registra el error handler sin las deprecations, así PHP las trata como siempre, también
      fuera del router. La regla de `pass` pasa a `Touch\Http\PasswordRule` (`@internal`), que usa también Clockwork.
      Tests de punta a punta: un `500` en el navegador con y sin las páginas de Twig, el mismo con curl, un `404` en el
      navegador con Twig, sin `debug`, secretos en el entorno, el `POST`, la query, la cookie y un `Authorization:
      Basic` que no aparecen, un warning (`500`) y una deprecation (`200` y al log) en una ruta, y el contenedor
      compilado. README (sección Whoops: qué se ve en cada caso, los warnings, las deprecations, las claves ocultas y
      `#[\SensitiveParameter]` para los argumentos, que Whoops solo muestra con `symfony/var-dumper`). Publicar
      `v1.6.0`.

Publicada en Packagist como `v1.6.0`.

### `v1.7.0`: sesiones en una caché PSR-6

**Por qué ahora.** El 2026-12-27 se decidió hacerla ya. La recomendación era esperar a que una aplicación la pidiera,
porque con PHP-FPM las sesiones en Redis ya funcionan con `session.save_handler`, y es una segunda persistencia entera.
Se hace ahora para que las sesiones de Touch puedan funcionar sin `$_SESSION`, sin `session_start()` y sin `php.ini`,
que es lo que necesitan los servidores de larga vida (RoadRunner, Swoole, FrankenPHP en modo worker), y para que una
aplicación pueda guardarlas en la caché que ya tiene.

**Objetivo:** con `SessionProvider(['persistence' => ['cache' => ['pool' => '...']]])`, la sesión se guarda en un pool
PSR-6 del contenedor, y todo lo demás funciona igual: CSRF, flash, volver al formulario y el informe de Clockwork.

**Terminado cuando:** con la caché, los tests de punta a punta de las sesiones pasen igual que con las de PHP (login
con `regenerate()`, flash, formulario, CSRF y logout); un id inventado, uno con caracteres que PSR-6 prohíbe y un fallo
al guardar respondan como dicen las decisiones; dos peticiones en paralelo tras un cambio no pierdan la sesión; sin la
caché, todo responda igual que en `v1.6.0`; y `composer check` y la suite de sesiones sin Twig sigan en verde.

#### Decisiones

1. **Una persistencia propia sobre PSR-6, no `mezzio/mezzio-session-cache`.** Su persistencia (1.18) usa un solo
   número para la vida de la sesión en la caché (segundos), la de la cookie y las cabeceras de caché (minutos), cambia
   el id en cada cambio, acepta ids inventados si eso se apaga, usa la cookie como clave PSR-6 sin validarla y no mira
   si `save()` falla. Arreglarlo envolviéndola tocaría todos sus métodos y dependería de sus detalles internos. Touch ya
   usa de `mezzio/mezzio-session` la `Session` y sus traits de la cookie y las cabeceras: basta con añadir `psr/cache`
   y la implementación que elija la aplicación (Symfony Cache, laminas-cache...).
2. **El pool es un id del contenedor** (`persistence.cache.pool`, obligatorio), no un objeto: las opciones van en las
   definiciones, y el contenedor compilado no puede guardar objetos. Además el pool lo configura la aplicación (Redis,
   una base de datos...) como cualquier otro servicio. Se recomienda uno propio para las sesiones, porque un `clear()`
   de la caché de la aplicación las cerraría todas. Al crear la aplicación se comprueba con `has()`; que sea un
   `CacheItemPoolInterface`, al primer uso: pedirlo en `boot()` lo crearía en cada petición, también en las de la API
   que no usan la sesión.
3. **El id solo cambia con `regenerate()`** (login, logout), como con las sesiones de PHP. Cambiarlo en cada cambio,
   como hace Mezzio, deja sin sesión a la segunda de dos peticiones en paralelo, que llega con el id que ya se borró.
4. **Solo valen los ids con el formato de Touch que existen en la caché:** 32 caracteres hexadecimales, de 16 bytes de
   `random_bytes()`. Un id inventado por el cliente se guardaría tal cual (fijación de sesión: es lo que evita
   `session.use_strict_mode` en PHP), y uno con `{}()/\@:` haría lanzar al pool, porque PSR-6 los prohíbe en las
   claves. Un id que no vale es como no tener cookie. La clave en la caché no lleva el id, sino `touch.session.` y
   los 32 primeros caracteres de su SHA-256: las implementaciones registran las claves en su logger (Symfony Cache lo
   hace), y el id es lo que da acceso a la sesión. Son 46 caracteres, dentro de los 64 que PSR-6 garantiza.
5. **Los fallos responden `500` y se registran, como hoy.** Si el pool lanza al leer, o al guardar `save()` lanza o
   devuelve `false`, la petición responde `500` sin la cookie. Mezzio no mira ese `false` y la sesión se perdería en
   silencio. Lo que el pool no avisa no se puede detectar (comprobar qué hace Symfony Cache con un Redis caído) y se
   documenta.
6. **La vida de la sesión es `persistence.cache.lifetime`**, en segundos, por defecto `session.gc_maxlifetime`, como
   con las sesiones de PHP. No sirve `cache_expire`: ya son los minutos de las cabeceras de caché. Se renueva en cada
   petición que usa la sesión, aunque no cambie, porque PHP también cuenta la vida desde el último acceso; PSR-6 no
   puede renovar sin escribir, así que es una escritura por petición que usa la sesión, como el driver de caché de
   Laravel. La cookie se manda como hoy: cuando la sesión cambia.
7. **Sin bloqueo.** Dos peticiones a la vez pueden pisarse los cambios, como con `non_locking`. PSR-6 no tiene
   bloqueos, y añadirlos pediría otra dependencia (p. ej. `symfony/lock`). Se documenta, y en Clockwork sale como
   `Non-locking: yes`.
8. **Una sesión que queda vacía se borra de la caché y su cookie se manda caducada:** no queda nada que guardar, ni
   un id que no apunta a nada. La cookie caducada solo va si la petición traía una. Por lo mismo, un `regenerate()`
   que no guarda ningún dato no deja sesión, a diferencia de PHP.
9. **Lo demás no cambia.** Las opciones de la cookie y de las cabeceras (`name`, `cookie_*`, `cache_limiter`,
   `cache_expire`) valen igual, con los mismos valores por defecto, de `php.ini` y de Touch. `persistence.ext` y
   `persistence.cache` no van juntos. Con la caché, Touch no toca `session.use_strict_mode` y no necesita
   `mezzio/mezzio-session-ext`, solo `mezzio/mezzio-session`, `mezzio/mezzio-flash` y `psr/cache`. Sigue pidiendo
   `session.auto_start` apagado: con él, PHP abriría su propia sesión en cada petición, con su cookie, sus cabeceras
   de caché y el bloqueo de un archivo. Sin `lifetime` y con `session.gc_maxlifetime` en 0 o menos, la aplicación no
   se crea: las sesiones caducarían al guardarse. CSRF, flash, el formulario y el informe para Clockwork usan una
   interfaz interna (`TrackedPersistence`) que implementan las dos persistencias.
10. **Sin bloqueo, cada escritura mira lo que hay en la caché** (decidido al implementar, para la decisión 7):
    - Con un id que ya existía, solo se escribe si la entrada sigue en la caché. Si no, una petición lenta reviviría
      la sesión que un logout en paralelo acaba de cerrar, y mandaría su cookie. Sus cambios se descartan sin error.
      Reduce el riesgo, no lo elimina: entre leer y guardar queda una ventana que PSR-6 no permite cerrar.
    - Si al escribir la entrada no está, se comprueba que el pool responde borrando una clave que nunca es una
      sesión (`touch.session.probe`). Si falla, `500`. Symfony Cache convierte un error de lectura en "no está", y
      sin esto un Redis caído a mitad de petición parecería un logout. Con la clave de la sesión, una lectura que
      fallara una sola vez borraría una sesión viva.
    - Renovar la vida de una sesión sin cambios guarda lo que tiene la caché en ese momento, no lo que leyó la
      petición, para no pisar lo que otra guardó mientras tanto. Cuesta una lectura más.
    - Con la caché no se lanza `LogicException` si ya hubo salida antes de la respuesta, como con PHP: la sesión no
      depende de las cabeceras de PHP, y `headers_sent()` no es fiable en un servidor de larga vida. Sin
      `output_buffering`, la sesión se guarda pero la cookie no llega, y `ResponseEmitter` lo registra: lo dice el
      README.

Fuera: bloqueo, PSR-16 y otras persistencias, y pasar las sesiones de una persistencia a otra.

#### Pasos

Versión: `v1.7.0`, porque es una opción nueva y nada rompe compatibilidad.

- [x] 1. La persistencia (decisiones 1, 3 a 8 y 10) y sus opciones en `SessionProvider` (decisiones 2 y 9):
      `TrackedPersistence`, `CachePersistence` y la validación de `persistence.cache`. Tests con un pool en memoria
      que valida las claves como pide PSR-6 (el `ArrayAdapter` de `symfony/cache` solo lo hace con `zend.assertions`),
      un pool que falla, y `symfony/cache` en dev.
- [x] 2. De punta a punta y documentación: el fixture `SessionServer` con la caché (un pool de archivos de
      `symfony/cache` en un directorio temporal), los mismos casos que con las sesiones de PHP, los de las decisiones
      3 a 5 y 8, Clockwork en los dos órdenes y el contenedor compilado. CI (`symfony/cache` en el job "Core without
      plugins"), `suggest` de composer y README. Publicar `v1.7.0`.

Publicada en Packagist como `v1.7.0`.

### `v1.8.0`: variables de entorno en la configuración y CORS

**Por qué estas dos.** El 2026-12-27 se comparó Touch con Laravel, Symfony, Slim, Mezzio, Leaf, Flight y Tempest, y se
ordenó lo que falta por lo común que es en una API y por el tamaño del cambio. Estas son las dos primeras: casi toda
API en producción las necesita, y ninguna pide un gran cambio. El resto de esa lista está en "Más adelante".

**Objetivo:** que `config.yml` lea variables de entorno (`${DB_PASSWORD}`), para no escribir secretos en el archivo y
configurar cada entorno (Docker, la nube) sin tocarlo; y que una API se pueda llamar desde un frontend de otro
dominio, con un middleware de CORS del núcleo.

**Terminado cuando:** una variable de entorno llegue a cualquier valor de la configuración, también a `env`, `debug`
y las conexiones de Eloquent; una que falta sin valor por defecto pare la aplicación al crearla con un mensaje claro;
con `CorsMiddleware`, un navegador de un origen permitido pueda llamar a la API, preflight incluido, y vea también
los errores (`404`, `422`, `500`); uno no permitido no reciba cabeceras de CORS; sin usarlos, todo responda igual que
en `v1.7.0`, salvo los textos `"true"` y `"false"` de la decisión 2; y `composer check` siga en verde, con la suite
`core` sin los paquetes de los plugins.

#### Decisiones: variables de entorno

1. **La sintaxis de Docker Compose: `${VAR}` y `${VAR:-valor}`**, en cualquier texto de la configuración (también en
   medio de un texto, en listas y en claves anidadas; no en los nombres de las claves). Es la que ya conoce quien
   despliega con Docker. `:-` usa el valor por defecto si la variable no existe o está vacía, como en Compose, y
   `$${...}` es un `${...}` literal. Una variable que no existe y no tiene valor por defecto da
   `InvalidConfigException` al crear la aplicación, con su nombre y la clave, nunca con valores: un secreto que falta
   debe parar el arranque, no fallar más tarde con un error confuso de la base de datos. Decidido al implementar: un
   `${` que no es ninguna de las dos formas (sin cerrar, un nombre que no vale, llaves en el valor por defecto) también
   es un error, porque un error de escritura no debe pasar en silencio; los `$` delante de una `{` se leen por pares,
   como en Compose, y cualquier otro `$` no cambia (`pa$$word`); una variable vacía sin `:-` da un texto vacío.
2. **El valor es siempre un texto**, aunque sea `${VAR}` entero. Convertirlo como hace YAML haría de una contraseña
   `123456` un número y de `1e3` un `1000.0`. Las claves de Touch que no son texto aceptan lo que da una variable:
   `debug` acepta también `"true"` y `"false"`, sin distinguir mayúsculas, y también las opciones booleanas de las
   conexiones de Eloquent (`strict`, `sticky`...), donde un `"false"` de texto contaba como verdadero. Vale para
   cualquier texto, venga o no de una variable: un `"false"` entre comillas que Laravel trataba como verdadero era un
   fallo silencioso. Es el único cambio sin usar variables, y lo dice el README.
3. **Se leen de `$_ENV`, después de `$_SERVER` y después de `getenv()`**, como Symfony. Con el `variables_order` de
   producción de PHP (`GPCS`), `$_ENV` está vacío y PHP-FPM las deja en `$_SERVER` y `getenv()`. Un nombre que
   es de la petición solo se lee del entorno real del proceso (`getenv($name, local_only: true)`): bajo FPM, la
   petición llega a `$_SERVER`, a `getenv()` y, si `variables_order` lleva `E`, también a `$_ENV`, y la controla el
   cliente. Son las `HTTP_*` (las cabeceras), las meta-variables CGI (`QUERY_STRING`, `CONTENT_TYPE`...) y las de PHP
   y los servidores (`REQUEST_URI`, `PHP_AUTH_PW`, `REDIRECT_*`...): como la configuración se carga en cada
   petición, un `${QUERY_STRING}` sería entrada del cliente. Una de ellas que solo carga un dotenv no se ve. Los
   prefijos son solo `HTTP_`, `PHP_AUTH_` y `SSL_CLIENT_`; lo demás son nombres exactos, y de `REDIRECT_*` y `ORIG_*`
   (los que Apache y PHP derivan de la petición) se bloquean los que, sin esos prefijos, son de la petición. Así no
   se tapan nombres habituales de la aplicación como `REDIRECT_URI` (OAuth) o `REQUEST_TIMEOUT`.
4. **Touch no carga archivos `.env`.** En producción las variables las pone el entorno (Docker, systemd, el hosting),
   y un `.env` en el servidor es una fuente común de fugas (en el directorio público, dentro de la imagen de
   Docker...). Para desarrollo, el README muestra cómo cargar uno con `symfony/dotenv` o `vlucas/phpdotenv` antes de
   crear la aplicación: dos líneas, sin una dependencia más en el núcleo.
5. **Se leen en cada arranque**, como el resto de la configuración, que se carga en cada `build()` y no va al
   contenedor compilado: una variable que cambia se ve sin borrarlo.

#### Decisiones: CORS

6. **En el núcleo, como `Touch\Http\CorsMiddleware`** (`@api`, `final`), sin dependencias. Touch es API-first, y casi
   toda API que un navegador llama desde otro dominio lo necesita; al no traer paquetes, el núcleo sigue mínimo. Se
   configura con argumentos con nombre y se engancha en `index.php`, no con una clave de la configuración: así queda a
   la vista, y los orígenes pueden venir de la configuración y de variables de entorno (`${FRONTEND_URL}`).
7. **Con `wrap()`, no con `middleware()`.** Un `middleware()` global no corre en los `404` y `405` ni ve el `500`
   final, y a una respuesta sin las cabeceras de CORS el navegador no deja que el JavaScript la lea: solo ve un error
   de red. Con `wrap()`, todas las respuestas las llevan, también los errores.
8. **Responde él mismo el preflight** (`OPTIONS` con `Origin` y `Access-Control-Request-Method`) de un origen
   permitido, con `204`, antes del router. El preflight nunca lleva credenciales, y un middleware de autenticación de
   la aplicación lo rechazaría con `401`. El de un origen no permitido sigue al router (el `OPTIONS` de siempre, sin
   cabeceras de CORS, y el navegador lo bloquea).
9. **Los orígenes son una lista exacta o `['*']`**, cada uno `esquema://host[:puerto]`, sin path ni `/` final. Uno
   mal escrito (`https://app.com/`, sin esquema) da `InvalidArgumentException` al crear el middleware, porque nunca
   coincidiría y costaría ver por qué. También `credentials: true` con `'*'`: el estándar lo prohíbe, y devolver
   cualquier origen con credenciales dejaría a cualquier web leer la API con las cookies del usuario. Por lo mismo,
   `credentials: true` con `'null'`: cualquier web manda `Origin: null` desde un iframe con sandbox. `'null'` solo vale
   si está en la lista, y con `'*'`. Decidido al implementar, también son errores el puerto por defecto
   (`https://app.com:443`, que el navegador no manda), `'*'` junto a otros orígenes, un usuario en la URL y los hosts
   que no son ASCII; otros esquemas (`capacitor://localhost`, de las apps móviles) valen. Los patrones
   (`https://*.example.com`) quedan fuera por ahora.
10. **Valores por defecto como los de Laravel**, salvo los orígenes, que son obligatorios: se permiten los métodos y
    las cabeceras que pida el preflight, no se expone ninguna cabecera, `credentials` es `false` y `maxAge` no se
    manda. `methods` y `headers` son `['*']` por defecto, que devuelve lo que pide el preflight y nunca un `*`
    literal, así que funciona también con credenciales. Toda respuesta cuyo CORS depende del origen (todas, salvo con
    `'*'`) lleva `Vary: Origin`, para que una caché no sirva a un origen la cabecera de otro. Con `'*'`, toda respuesta
    lleva `Access-Control-Allow-Origin: *`, venga `Origin` o no: así una caché compartida no guarda una respuesta sin
    la cabecera para servirla a un navegador. El README avisa de que el JavaScript solo lee `Location` (la de un `201`)
    o una cabecera propia si está en `exposedHeaders`.

Fuera: cargar archivos `.env`, tipos en las variables (`${VAR:int}`), patrones de orígenes y CORS por ruta o grupo.

#### Pasos

Versión: `v1.8.0`, porque son dos cosas nuevas y nada rompe compatibilidad.

- [x] 1. Variables de entorno (decisiones 1 a 5): en la carga de la configuración, antes de validar su estructura.
      Tests en la suite `core`: las dos formas, en medio de un texto, en listas y anidadas, el `$$`, una que falta (el
      mensaje sin valores), `$_ENV`, `$_SERVER` (y que no lee las `HTTP_*`) y `getenv()`, `debug` como texto, y con el
      contenedor compilado. README (claves de la configuración, `.env` en desarrollo) y `config.example.yml`.
- [x] 2. CORS (decisiones 6 a 10): `CorsMiddleware`. Tests en la suite `core`: un origen permitido y uno no, `'*'`,
      con y sin credenciales, el preflight (también con un middleware de autenticación global), los `404`, `422` y
      `500` con las cabeceras, `Vary`, `exposedHeaders`, `maxAge` y los orígenes mal escritos. README (sección
      Middleware o una propia, y la tabla de la API pública) y PublicApiTest. Publicar `v1.8.0`.

Publicada en Packagist como `v1.8.0`.

### `v1.9.0`: respuestas, proxies de confianza, URLs de rutas y Monolog

**Por qué estas cuatro.** El 2026-12-28 el autor pidió hacer las tareas de "Para APIs" que no necesitan una decisión
suya: las cuatro piden solo decisiones habituales, que se toman aquí y quedan anotadas con su porqué.

**Objetivo:** las respuestas REST que faltan (`201`, `204`, descargas); que detrás de un balanceador Touch vea el
esquema, el host y la IP real del cliente; generar las URLs de las rutas con nombre, también en Twig; y configurar
Monolog desde `config.yml`.

**Terminado cuando:** las cuatro funcionen con tests (las de las peticiones, en la suite `core`); sin usarlas, todo
responda igual que en `v1.8.0`; y `composer check` siga en verde, también la suite `core` sin los paquetes de los
plugins.

#### Decisiones: respuestas

1. **Tres métodos nuevos en `Response`**, compatibles con los que hay:
   - `created($data, $location)`: `201` con `Location` y el JSON;
   - `noContent()`: `204` sin cuerpo ni `Content-Type`;
   - `download($archivo, $nombre)`: el archivo como adjunto.
   `Response` es `@api` y `final`: añadir métodos estáticos no rompe a nadie.
2. **`download()` acepta una ruta o un stream PSR-7**, para un archivo del disco o algo generado (un CSV). Con un
   stream, el nombre es obligatorio.
   - **Cuerpo:** el archivo no se carga en memoria: se abre como stream, y `ResponseEmitter` ya lo manda por trozos.
   - **Cabeceras:** lleva `Content-Length` si se conoce. El `Content-Type` es el que se pase, o
     `application/octet-stream`; nunca se adivina por el contenido, porque un navegador podría ejecutar como HTML lo
     que subió un usuario.
   - **`Content-Disposition: attachment`**, con `filename` (ASCII) y `filename*` (UTF-8, RFC 6266), sin
     `"`, `\` ni caracteres de control, para que un nombre no rompa la cabecera.
   - **Errores:** un archivo que no existe o no se puede leer lanza al llamarlo, no al enviarlo, así que es un `500`
     que se registra.
   - **Seguridad:** comprobar que la ruta no sale del directorio que toca es cosa de la aplicación, y lo dice el
     README. Mostrar el archivo en el navegador (`inline`) queda fuera por ahora.
   - **Decidido al implementar:**
     - `created()` admite `null`: un `201` solo con `Location` es habitual en REST.
     - Un `204` y un `201` vacío ya no llevan `Content-Type`, tampoco los que una ruta hace a mano: antes el
       decorador de `JsonStrategy` de league les ponía `application/json`, y PHP su `text/html`. Un `204` no tiene
       contenido. Es el único cambio sin usar lo nuevo, y lo dice el README.
     - En un `HEAD`, el emisor no lee el cuerpo, que en una descarga sería leer el archivo entero para nada.

#### Decisiones: proxies de confianza

3. **Nada es de confianza por defecto, como en Symfony y Laravel.** Una clave nueva, `trusted_proxies`, admite:
   - una lista de IPs y rangos CIDR, IPv4 e IPv6;
   - un texto separado por comas, para que venga de una variable (`${TRUSTED_PROXIES}`);
   - `'*'`, que confía solo en quien se conecta, para cuando la aplicación solo es accesible a través del proxy
     (Heroku, Cloud Run...).
   Sin la clave, las cabeceras `X-Forwarded-*` no se miran: cualquier cliente podría mandarlas. Un valor mal escrito
   da `InvalidConfigException` al crear la aplicación.
4. **Solo las `X-Forwarded-*`** (`For`, `Proto`, `Host` y `Port`), y no `Forwarded` (RFC 7239). Son las que mandan
   nginx, Traefik, AWS, Google Cloud y Cloudflare. Leer las dos obligaría a decidir qué hacer cuando no coinciden
   (Symfony lanza una excepción).
5. **Si quien se conecta es de confianza**, la URI de la petición lleva el esquema, el host y el puerto de las
   cabeceras. Así `cookie_secure: 'auto'` de las sesiones y las URLs absolutas funcionan detrás del proxy, sin tocar
   nada más.
   - **La IP del cliente** es la primera de `X-Forwarded-For` empezando por la derecha que no es de un proxy de
     confianza, como en Symfony: las de la izquierda las pudo escribir el cliente.
   - **Valores que no valen:** un `Proto` que no es `http` ni `https`, un `Host` o un `Port` que no valen, o una IP
     mal escrita no se usan, y la petición sigue con lo que vio PHP.
   - **Decidido al implementar y en la revisión:**
     - `Proto`, `Host` y `Port` toman el primer valor, como Symfony, así que el proxy tiene que sobrescribir esas
       cabeceras, no añadirlas: el README lo avisa, con la configuración de nginx.
     - En `For`, una entrada que no es una IP corta la búsqueda (Symfony la salta), para no tomar como cliente lo
       que se escribió a su izquierda. El cliente queda como la última IP de confianza vista, que nunca escribe el
       cliente. Devolver `''` juntaría a todos en el mismo cubo del futuro límite de peticiones.
     - `::ffff:a.b.c.d` cuenta como `a.b.c.d`, para los servidores de doble pila.
     - Con `'*'` y un `REMOTE_ADDR` que no es una IP (vacío, un socket), no se confía en nadie: si no se sabe quién
       se conecta, no se le puede confiar nada.
6. **La IP del cliente sale de `Request::clientIp()`**, un método nuevo (compatible), con `REMOTE_ADDR` cuando no hay
   proxy. No se cambia `REMOTE_ADDR` en los server params: ese valor es de PHP, y quien lo lea debe ver lo que vio
   PHP. Lo usará el futuro límite de peticiones.

#### Decisiones: URLs de rutas

7. **En PHP ya existe**: el `Router` de Touch hereda `generateUrl()` de league/route 7 (`setName()` en la ruta).
   Touch lo documenta y lo prueba con grupos, con las clases `Route` y con su `prepareRoutes()`, que ya conserva las
   rutas con nombre.
8. **En Twig, `path('nombre', {id: 5})`**, que da el path. Las URLs absolutas no van en Twig por ahora: dependen de
   la petición en curso, que en un servidor de larga vida no es la del contenedor. El README muestra cómo hacer una
   absoluta en una ruta con la URI de la petición, que con los proxies (decisión 5) ya es la correcta.

#### Decisiones: Monolog

9. **Un plugin, `MonologProvider`**, que registra el `LoggerInterface` que ya usa Touch. Monolog es una dependencia
   (`monolog/monolog`, en `suggest`), y el núcleo sigue con su `ErrorLogLogger` sin ella.
10. **Una clave `logging` corta.** Lo habitual se configura con ella; para más, se define un `LoggerInterface` propio
    en `definitions`, que gana a los providers.
    - `path`: por defecto `php://stderr`, lo que espera Docker; una ruta relativa sale del directorio de `config.yml`,
      como `views`.
    - `level`: por defecto `debug`, como Laravel.
    - `format`: `line` o `json`, para los que leen los logs en la nube.
    - `channel`: por defecto `app`.
    Rotar los archivos queda fuera (logrotate, o un handler propio).
11. **Un archivo de log que no se puede escribir no tumba la aplicación ni pierde nada** (decidido en la revisión):
    si falla, el registro va a `error_log()`, como hace el núcleo sin Monolog (`FallbackGroupHandler`). Sin esto,
    `ThrowableHandler` ignora los fallos del logger para no cambiar la respuesta, y los `500` no quedarían en ningún
    sitio.
12. **Monolog 3, sin `conflict` en `composer.json`:** un `conflict` impediría actualizar Touch a quien usa Monolog 2
    sin usar `MonologProvider`. `MonologProvider` lo comprueba al crear la aplicación, con un mensaje claro.

Fuera: `Forwarded` (RFC 7239), `inline` en las descargas, `url()` absoluta en Twig y la rotación de logs.

#### Pasos

Versión: `v1.9.0`, porque son cuatro cosas nuevas y nada rompe compatibilidad (el `Content-Type` de los `204`, de la
decisión 2, es una corrección).

- [x] 1. Respuestas (decisiones 1 y 2): los tres métodos, tests en la suite `core` (también una descarga de un
      archivo grande por el emisor sin cargarlo en memoria, y nombres con comillas, UTF-8 y saltos de línea) y
      README.
- [x] 2. Proxies de confianza (decisiones 3 a 6): la clave en la configuración, la petición y `clientIp()`. Tests en
      la suite `core`: sin la clave, con una IP, un rango, IPv6, `'*'` y una lista por comas; una cadena de
      `X-Forwarded-For` con IPs de confianza y escritas por el cliente; valores que no valen; y `cookie_secure: 'auto'`
      de las sesiones detrás del proxy (en la suite de sesiones). README.
- [x] 3. URLs de rutas (decisiones 7 y 8): tests de `generateUrl()` con grupos, clases `Route` y `prepareRoutes()`,
      `path()` en Twig y README.
- [x] 4. Monolog (decisiones 9 a 12): `MonologProvider`, tests, CI (`monolog/monolog` en el job "Core without
      plugins") y README. Publicar `v1.9.0`.

Publicada en Packagist como `v1.9.0`.

### `v1.9.1`: un JSON mal formado responde `400`

**Por qué.** Hoy un cuerpo `application/json` que no se puede leer da `[]` en `body()`, y `validate()` responde
`422` con "campo obligatorio" en cada campo: el cliente busca el error en sus datos cuando lo que falla es la
sintaxis. El 2026-12-28 el autor decidió que es una corrección.

**Objetivo:** que un cuerpo que dice ser JSON y no lo es responda `400` en problem+json con el motivo.

**Terminado cuando:** lo anterior funcione con tests en la suite `core` (también con el servidor embebido); todo lo
demás responda igual que en `v1.9.0`; y `composer check` siga en verde.

#### Decisiones

1. **Es una corrección y va en `v1.9.1`**, decidido por el autor. El RFC 9110 reserva el `422` para un contenido
   bien formado que no se puede procesar, y un JSON roto no está bien formado: es un `400`. Ninguna aplicación puede
   depender de recibir `[]` por un JSON roto, porque no distingue eso de un cuerpo vacío.
2. **Solo cuando el `Content-Type` dice JSON**: `application/json` o un tipo `+json` (RFC 6839, como
   `application/problem+json` o `application/merge-patch+json`), en mayúsculas o minúsculas y con parámetros
   (`; charset=utf-8`). Sin `Content-Type` o con otro, todo sigue como hoy: `body()` lee el JSON si lo es y si no da
   `[]`. Un texto que no es JSON no es un error si el cliente no dijo que lo era, y así el cambio queda en el caso que
   es sin duda un error del cliente.
3. **Un cuerpo vacío o solo con espacios da `[]`**, también con `Content-Type` JSON: muchos clientes lo ponen
   siempre, también en un `DELETE` o un `POST` sin cuerpo.
4. **Un JSON válido que no es objeto ni lista** (`5`, `"x"`, `true`, `null`) sigue dando `[]`, y la validación
   responde `422`: la sintaxis es correcta y lo que no vale es el contenido, que es lo que significa el `422`.
5. **Lanza al leer el cuerpo** (`body()` y `validate()`), no al crear la petición: una ruta que no lee el cuerpo, un
   `404` o un `405` responden como antes, y no se decodifica el JSON en las peticiones que no lo usan. Lanza
   `BadRequestException` de league/route, que `ThrowableHandler` ya convierte en un `400` (problem+json, o la página
   de error en HTML) y no registra, porque es un error del cliente. No hay clase nueva: no añade API pública, y quien
   quiera tratarlo aparte captura `BadRequestException`. Un formulario ya parseado (`getParsedBody()` no vacío) gana
   como hoy y no se mira el JSON.
6. **El `detail` dice qué falló, con el mensaje de PHP** (`Syntax error`, `Malformed UTF-8 characters...`,
   `Maximum stack depth exceeded`): ayuda al cliente y no lleva nada del cuerpo ni del servidor. Un anidamiento más
   profundo del que PHP decodifica por defecto (profundidad 512) también es un `400`.
   - **Decidido al implementar y en la revisión:**
     - Un BOM de UTF-8 antes del JSON es un `400` (`Syntax error`). El RFC 8259 permite ignorarlo, pero antes daba
       `[]`, así que esos clientes ya no funcionaban; ahora por lo menos reciben el motivo.
     - Con dos cabeceras `Content-Type` el tipo no es JSON y todo sigue como antes (`[]`): el RFC 9110 no admite dos
       valores en esa cabecera, y no se adivina cuál vale.
     - `FormMiddleware` (formularios HTML) solo vuelve al formulario con un `422`: un JSON mal formado es un `400`
       con la página de error, no una redirección.

#### Pasos

- [x] 1. `Request::body()` y `validate()` lanzan `BadRequestException` con un JSON mal formado (decisiones 2 a 6),
      con tests unitarios y de punta a punta, el README (Request class, errores y validación) y el invariante I4 de
      `THREAT-MODEL.md`.
- [x] 2. Publicar `v1.9.1`.

Publicada en Packagist como `v1.9.1`.

### `v1.10.0`: los argumentos de las rutas, para `touch-data`

**Por qué.** El 2026-12-28 el autor decidió que el DTO va en un paquete aparte, `touch-data`, con Valinor, y que
Touch dé un punto de extensión pequeño y `@api` para que la ruta reciba el DTO como parámetro, ya validado. Hoy Touch
(el `JsonStrategy` de league) llama siempre a la ruta con `($request, $args)`.

**Objetivo:** que un servicio del contenedor decida con qué argumentos se llama a una ruta; sin él, todo igual.

**Terminado cuando:** funcione con tests en la suite `core` con cada forma de ruta; sin el servicio, todo responda
igual que en `v1.9.1`; un resolver con Valinor funcione con él (probado en el scratchpad, sin añadir Valinor a
Touch); y `composer check` siga en verde, también la suite `core` sin los paquetes de los plugins.

#### Decisiones

1. **Una interfaz `@api` con un método**, `Touch\Http\ArgumentResolver`:
   `resolve(callable $handler, ServerRequestInterface $request, array $args): ?array`. Devuelve los argumentos de
   la ruta (una lista, o por nombre de parámetro) o `null` para llamarla como siempre, con `($request, $args)`.
   Solo decide los argumentos: Touch sigue llamando a la ruta y convirtiendo en JSON lo que devuelve, así el punto
   de extensión hace una sola cosa y no puede cambiar la respuesta (la `InvocationStrategy` de Slim llama ella misma
   a la ruta; aquí no). Con `null`, un resolver que no reconoce una ruta no tiene que saber cómo la llama Touch.
2. **Se registra en el contenedor con el nombre de la interfaz**, como `HtmlErrorRenderer`: en `definitions` o
   desde un provider, que es lo que hará `touch-data`. Sin él no cambia nada. Hay uno solo, sin cadena: quien
   necesite varios los junta en el suyo.
3. **Recibe la ruta ya resuelta**, como la va a llamar Touch: la clase del contenedor con su método, el objeto
   invocable o, de un `RequestHandlerInterface`, `[$handler, 'handle']`. Así puede leer sus parámetros con
   reflexión, que es lo que hace Valinor (`argumentsMapper()->mapArguments()`).
4. **La respuesta automática a `OPTIONS` no pasa por él**: no es una ruta de la aplicación, y así un resolver no
   tiene que conocerla.
5. **Se llama justo antes de la ruta**, después de sus middleware y los de su grupo: la autenticación o el CSRF ya
   pasaron cuando se lee el cuerpo. Lo que lance va al manejador de errores como cualquier error de la ruta:
   `ValidationException` da un `422`, una excepción HTTP su status (un JSON mal formado, `400`) y cualquier otra un
   `500` que se registra. Así `touch-data` responde los errores con el mismo formato que `validate()`.
6. **`TouchStrategy` recibe el resolver como último parámetro opcional** de su constructor, y su factory lo pide al
   contenedor. `TouchStrategy` es `@api` y `final`: un parámetro opcional al final no rompe a nadie.
7. **Versión `v1.10.0`**: añade API pública sin romper nada.
   - **Decidido en la revisión:**
     - Los argumentos van primero por posición y después por nombre (PHP no admite uno por posición tras uno por
       nombre), y cada parámetro obligatorio de la ruta tiene que recibir uno. `[]` llama a la ruta sin argumentos:
       no es lo mismo que `null`. Lo que la ruta no puede recibir (un nombre que no tiene, uno que falta) es un error
       de programación: un `500` que se registra. Lo dicen el docblock y el README.
     - La firma queda con tres parámetros, sin un objeto de contexto, porque se lee mejor. Añadir uno más rompería a
       quien la implementa; si algún día un resolver necesita algo más de la ruta (su nombre, su grupo), puede ir
       como atributo de la petición, sin cambiar la firma.

#### Pasos

- [x] 1. `ArgumentResolver`, el resolver en `TouchStrategy` y su factory, tests (closure, `[Clase::class,
      'método']` del contenedor, `'Clase::método'`, invocable, `RequestHandlerInterface`; argumentos por posición y
      por nombre; `null`; `422`, `400` y `500` desde el resolver; `OPTIONS` y `HEAD`; contenedor compilado), README
      (sección nueva y tabla de clases `@api`) y `PublicApiTest`.
- [x] 2. Comprobar en el scratchpad un resolver con Valinor 2.8 (`mapArguments()` con un `HttpRequest` hecho con
      los `$args`, la query, `body()` y la petición) contra este Touch. Funcionó: un DTO válido da `201`, uno
      inválido `422` con los errores por campo, un JSON mal formado `400`, `#[FromRoute] int $id` llega como `int` a
      un controlador, una ruta de siempre recibe `($request, $args)` y el `OPTIONS` automático no pasa por él.
- [x] 3. Publicar `v1.10.0`.

Publicada en Packagist como `v1.10.0`.

### `v1.11.0`: límite de peticiones

**Por qué.** Es lo más común que le faltaba a una API después de `touch-data`. El 2026-12-28 el autor decidió que
sea un middleware que se pone a mano en una ruta o un grupo, que se cuente en una caché PSR-6 y con token bucket.

**Objetivo:** que una ruta o un grupo limite cuántas peticiones acepta de cada cliente y responda `429` con
`Retry-After` cuando se pasan.

**Terminado cuando:** funcione con tests en la suite `core`, sin los paquetes de los plugins; sin ponerlo, todo
responda igual que en `v1.10.0`; y `composer check` siga en verde.

#### Decisiones

1. **Un middleware que se pone a mano**, decidido por el autor: `->middleware(new RateLimit(...))` en una ruta o
   un grupo, o en el tercer parámetro de `group()`. Sin él, nada se limita.
   ```php
   $storage = new CacheRateLimitStorage($pool); // cualquier pool PSR-6
   $app->route()->post('/login', $login)->middleware(new RateLimit($storage, 'login', max: 5, perSeconds: 60));
   ```
2. **Token bucket**, decidido por el autor: cada cliente tiene un balde de `max` fichas que se rellena con `max`
   fichas cada `perSeconds`, poco a poco; cada petición gasta una. Permite una ráfaga de hasta `max` y después el
   ritmo del relleno, sin el doble que deja pasar una ventana fija en el cambio de minuto.
3. **Se cuenta en una caché PSR-6**, decidido por el autor: cualquier pool (archivos, Redis o APCu con
   `symfony/cache`), como las sesiones. No es atómico: con peticiones a la vez del mismo cliente, unas pocas pueden
   pasar del límite, y el README lo dice. El almacén es una interfaz `@api`, `RateLimitStorage`, para que uno
   atómico (Redis con un script) pueda llegar en una versión menor. `psr/cache` y `psr/clock` pasan a `require`:
   solo son interfaces, como `psr/log`.
4. **Cada límite tiene un nombre y cuenta por cliente.** El cliente es la IP de `clientIp()` (con los proxies de
   confianza) o lo que devuelva una función `by` (el id del usuario, el token), para cuando hay autenticación. El
   nombre es obligatorio: dos límites con nombres distintos no comparten fichas, y el mismo nombre en varias rutas
   las comparte. La clave de la caché es un hash del nombre y del cliente, así cumple las reglas de PSR-6 y la caché
   no guarda las IPs a la vista (es un hash, no un cifrado: ver abajo).
5. **La respuesta:** cuando no quedan fichas, un `429` como los demás errores (problem+json, o la página de error en
   HTML) con `Retry-After` en segundos (RFC 9110). Las respuestas que pasan llevan `X-RateLimit-Limit` y
   `X-RateLimit-Remaining`, como Laravel y GitHub; las cabeceras del borrador del IETF (`RateLimit`,
   `RateLimit-Policy`) aún cambian y no se usan.
6. **Si la caché falla**, la excepción sigue su camino: un `500` que se registra, como las sesiones en caché.
7. **Versión `v1.11.0`**: añade API pública sin romper nada.
   - **Decidido al implementar y en la revisión:**
     - **Una IPv6 cuenta por su prefijo `/64`**: un cliente suele tener un `/64` entero y podría ir cambiando de
       dirección. Una IPv4 cuenta entera. Con `by`, cuenta lo que devuelva.
     - **Si `by` devuelve `null` o `''`** (un visitante sin usuario), cuenta la IP. El README avisa que `by` debe usar
       lo que dejó la autenticación, nunca una cabecera del cliente, que podría elegir cualquier balde.
     - **La IP sale del mismo sitio que `clientIp()`**, también si un middleware cambió la petición por otra PSR-7.
       Las peticiones sin dirección (sin `REMOTE_ADDR`) comparten un balde.
     - **La clave es un hash, no un cifrado**: quien lea la caché podría adivinar las IPs probándolas todas. Lo dicen
       el docblock y el README.
     - **Topes**: `max` hasta 1 000 000 y `perSeconds` hasta un año, para que ningún cálculo se desborde. El almacén
       también acota lo que calcula, porque es `@api` y se puede llamar directamente.
     - **El almacén lleva su propio reloj**: `take()` no recibe la hora, y uno con Redis usará la de Redis.
     - **Un valor en la caché que no es un balde** cuenta como balde lleno, sin avisos ni errores.
     - **Si la caché no guarda** (`save()` devuelve `false`), es un `500`: muchas cachés no lanzan cuando están
       caídas, y el límite quedaría apagado sin que nadie lo sepa. Un rechazo no escribe en la caché: el último balde
       guardado basta.
     - **Es para rutas y grupos**: con `wrap()` contaría también los `404` y `405`, y como `middleware()` global las
       respuestas automáticas a `OPTIONS`, que en una ruta o un grupo no cuentan. `HEAD` cuenta como `GET`.
     - **Un reloj que retrocede no rellena dos veces**: el balde guarda la hora más tardía de las dos.
     - **Las cabeceras de dos límites en una ruta** son las del exterior, y una respuesta de error de la ruta (un
       `422`) gasta ficha pero no las lleva. Lo dice el README.

#### Pasos

- [x] 1. `RateLimit`, `RateLimitStorage`, `CacheRateLimitStorage` y el resultado que devuelve el almacén, con tests
      (balde lleno, ráfaga, relleno con el tiempo, `429` con `Retry-After`, cabeceras, nombres y clientes
      distintos, `by`, proxies de confianza, en una ruta y en un grupo, la caché que falla) y el README.
- [x] 2. Publicar `v1.11.0`.

### `touch-console` `v0.1.0`, con Touch `v1.12.0`

**Por qué.** Hoy, para ver las rutas, compilar el contenedor o vaciar las cachés al desplegar hay que escribir código
o borrar carpetas a mano. El 2026-12-29 el autor decidió que la consola va en un repositorio aparte,
`ericktucto/touch-console`, y eligió sus comandos.

**Objetivo:** que `vendor/bin/touch-console` liste las rutas, compile el contenedor, vacíe las cachés, diagnostique
la configuración y sirva la aplicación en desarrollo, sin configurar nada más que `bootstrap/app.php`.

**Terminado cuando:** los nueve comandos funcionen con tests en un proyecto de prueba; Touch `v1.12.0` y
`touch-data` `v0.2.0` den lo que la consola necesita sin romper nada; y los tres paquetes estén publicados.

#### Decisiones

1. **Repositorio aparte**, decidido por el autor: `ericktucto/touch-console`. Usa Touch como cualquier aplicación,
   solo con su API pública (`@api`); lo que falte se añade a Touch en una versión menor (paso 1).
2. **Los comandos de `v0.1.0`**, elegidos por el autor:

   | Comando | Qué hace |
   |---|---|
   | `route:list` | Las rutas: método, ruta, nombre, handler (`UserController::show`, o `Closure` con su archivo y línea) y middleware (los de la ruta y su grupo). Filtra por método, ruta o nombre, y con `--json` da JSON |
   | `route:url <nombre> id=5` | La URL de una ruta con nombre, con `generateUrl()` |
   | `serve` | El servidor de PHP (`php -S`) en `127.0.0.1:8000` sobre `public/`, con `--host` y `--port`. Los archivos que existen en `public/` se sirven como son. Solo para desarrollo, y lo dice |
   | `container:compile` | Compila el contenedor al desplegar, no en la primera petición |
   | `cache:clear` | Vacía el contenedor compilado y las cachés que declaran los providers (decisión 5) |
   | `container:list [filtro]` | Las entradas del contenedor |
   | `about` | Versiones de PHP, de Touch y de los paquetes `touch-*`, providers, extensiones (`mbstring`, `apcu`, `redis`), si el contenedor está compilado y los proxies de confianza |
   | `config:show [clave]` | `config.yml` con las variables de entorno ya puestas, en YAML, con las contraseñas, tokens, secretos y claves ocultos |
   | `config:check` | Arranca la aplicación y dice si algo falla (YAML, una variable de entorno, un provider, una definición), con código de salida `1` |

   Los demás (`down`/`up`, generadores `make:*`, `shell`, `clockwork:clean`) esperan a hablarlo con el autor. Los
   que traerán otros paquetes (`touch-migrations`, `touch-auth`) esperan a esos paquetes, y con ellos el punto de
   extensión para registrar comandos.
3. **`bootstrap/app.php` y `vendor/bin/touch-console`**, decidido por el autor: el proyecto crea la aplicación y sus
   rutas en `bootstrap/app.php`, que devuelve el `Application`; `public/index.php` queda en
   `(require dirname(__DIR__) . '/bootstrap/app.php')->run();`. El paquete trae el ejecutable, que encuentra la raíz
   del proyecto por el autoload de Composer y carga ese archivo; si no existe o no devuelve un `Application`, lo
   dice y explica cómo crearlo. Nada que copiar.
4. **Con `symfony/console`**, decidido por el autor: es el estándar, cada comando es una clase corta, y trae ayuda,
   tablas y autocompletado. `touch-migrations` lo podrá reutilizar.
5. **Cada provider dice qué caché tiene**, decidido por el autor: Touch añade una interfaz `@api` pequeña,
   `CachingProvider`, con un método que devuelve las carpetas que se pueden vaciar cuando sea, porque se vuelven a
   llenar solas. La implementan `TwigProvider` (cuando su opción `cache` es una carpeta) y el `DataProvider` de
   `touch-data`. `cache:clear` vacía lo que digan, más el contenedor compilado, que encuentra solo. No toca
   sesiones ni límites de peticiones. Vacía el contenido y deja la carpeta; se niega a vaciar la raíz del proyecto o
   una carpeta fuera de él.
6. **Nombres en singular**, como los demás comandos: `route:list`, no `routes:list`.
7. **`container:compile`**: borra el archivo compilado y arranca la aplicación en otro proceso de PHP, que lo vuelve
   a escribir (en el mismo proceso, la clase vieja ya está cargada). Si `bootstrap/app.php` no activa la
   compilación, lo dice y no hace nada.
8. **`container:list` no dice de qué provider viene cada entrada**: PHP-DI no lo guarda.
9. **Las cachés del README de Touch** (arreglo de la documentación): el README pone el contenedor compilado en
   `var/cache` y dice que se borre en cada despliegue, pero también pone ahí las sesiones y el límite de peticiones,
   así que borrarla cerraría las sesiones de todos. El contenedor pasa a `var/cache/container`, y las sesiones y los
   límites a `var/sessions` y `var/rate-limit`, fuera de lo que se vacía.
10. **Versiones**: Touch `v1.12.0` (añade API pública), `touch-data` `v0.2.0` (antes de la 1.0, una función nueva es
    una versión menor) y `touch-console` `v0.1.0`. Se publican en ese orden, cada una con la confirmación del autor.
    - **Decidido al implementar y en la revisión (Touch `v1.12.0`):**
      - **Las carpetas de `cacheDirectories()` son absolutas**: una relativa se lee contra la carpeta actual, que no
        es la misma en el servidor web que en un comando. `TwigProvider` devuelve su opción `cache` tal como se dio,
        y el README la pide absoluta; `touch-console` se negará a vaciar una relativa.
      - **Una necesidad nueva de las cachés va en otra interfaz**: añadir un método a `CachingProvider` rompería a los
        providers que la implementan.
      - **`getKernel()` es para leer**: tras `create()` el kernel ya está construido, y `addProvider()` o cambiar el
        builder lanzan una `LogicException`.
      - **`handlerOf()` lee la propiedad `protected` de league/route con `ReflectionProperty`**: `getCallable()`
        crearía el controlador. Touch fija la versión mayor de league/route, así que la propiedad no cambia.
      - **El ejemplo del README que vacía las cachés es PHP, no un bucle de shell**: el de shell perdía las rutas con
        espacios al final y vaciaba otra carpeta con una ruta relativa. Se salta las relativas, las que no existen,
        `/` y la raíz del proyecto, y no sigue los enlaces simbólicos.

#### Pasos

- [x] 1. Touch `v1.12.0`, con tests y README:
      - `CachingProvider` (decisión 5), implementada por `TwigProvider`;
      - `Application::getKernel()`, para que la consola lea los providers (`about` y `cache:clear`);
      - una forma `@api` de leer el handler de una ruta sin crearlo (league/route lo guarda `protected`), para
        `route:list`;
      - el README con `bootstrap/app.php` como forma recomendada de armar el proyecto, y las carpetas de la
        decisión 9.
- [x] 2. Publicar Touch `v1.12.0`.
- [x] 3. `touch-data` `v0.2.0`: el `DataProvider` implementa `CachingProvider`; pide `ericktucto/touch` `^1.12`.
      Publicarla.
- [x] 4. El repositorio `touch-console`, armado como `touch-data`: `composer.json` (con `bin`, `symfony/console`
      `^7.4 || ^8.1` y `ericktucto/touch` `^1.12`), las mismas herramientas y la misma CI, el script de release,
      la licencia MIT, `CLAUDE.md` y su `TODO.md`, con estas decisiones.
- [x] 5. El ejecutable y la carga de `bootstrap/app.php` (decisión 3), con un proyecto de prueba en los tests.
- [x] 6. `route:list` y `route:url`.
- [x] 7. `container:compile`, `cache:clear` y `container:list`.
- [x] 8. `about`, `config:show` y `config:check`.
- [x] 9. `serve`.
- [x] 10. README, revisión y publicar `touch-console` `v0.1.0`. Lo que sigue está en el `TODO.md` de
      `touch-console`.
