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
| Fase 2 | Núcleo mínimo: Eloquent, Twig, Clockwork y Whoops pasan a ser plugins | En curso |
| Fase 3 | Features para APIs reales: validación, errores, 405, bodies de formulario | Pendiente |
| Primera estable | API pública congelada y documentada, tras las fases 2 y 3 | Pendiente |

## Ahora

Fase 2, paso 5: `ClockworkProvider`.

## Fase 2: núcleo mínimo con plugins

**Objetivo:** que el núcleo quede con contenedor, config y router, y que lo demás se active registrando un provider.

**Terminado cuando:** una API JSON funcione sin Eloquent, Twig ni Clockwork instalados; cada plugin se active con su
provider y tenga sus propios tests; y la CI siga en verde.

### Decisiones

1. **Providers solo por código**: `$kernel->addProvider(new TwigProvider(), ...)`, en orden, y error si se llama
   después de construir el contenedor. No desde `config.yml`: la config es un servicio del contenedor y se lee
   después de construirlo, mientras que `register()` corre antes; además, una clase en YAML queda fuera de psalm y
   del IDE. Se puede añadir más adelante sin romper nada.
2. **Plugins en este repo**, en `src/Plugin/<Nombre>/` (`Touch\Plugin\...`). Sus paquetes van a `suggest` y
   `require-dev`; `conflict` acota las versiones soportadas, y cada provider falla con un mensaje claro si falta su
   paquete (`AbstractServiceProvider::requirePackage()`). Los plugins de desarrollo (Whoops, Clockwork) solo lo
   comprueban en `boot()` y con `debug` activo, porque su paquete suele ir en `require-dev` y falta en producción.
   El núcleo nunca importa `Touch\Plugin\*`, para poder separarlos en paquetes cuando la API se congele.
3. **Clockwork depende de los demás, no al revés.** Twig y Eloquent no conocen Clockwork; `ClockworkProvider`, en
   `boot()`, se engancha a lo que haya en el contenedor. Lo que ocurre tras emitir la respuesta va en la interfaz
   opcional `TerminableProvider`.
4. **Entorno y debug son ajustes distintos**, como en Laravel (`APP_ENV` / `APP_DEBUG`) y Symfony (`kernel.debug`).
   `env` elige configuración; `debug` (en `config.yml`, por defecto `true` solo con `env: local`) decide el detalle
   de los errores y si se activan las herramientas de desarrollo. Los errores JSON detallados son del núcleo; Whoops
   y Clockwork son plugins que se registran siempre y se activan solos con `debug`, como Clockwork en Laravel.
   `testing` no activa `debug` por defecto: puede ser un servidor de QA accesible desde fuera.

### Pasos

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
- [ ] 5. `ClockworkProvider` con sus enganches a Twig, Eloquent y la aplicación (`league/event` se va con él), que
      se activa con `debug` en vez de con `env: local`. Desde el paso 3 las vistas de Twig no llegan a Clockwork:
      `ClockworkProvider` debe volver a registrar `TwigDataSource` si hay `TwigProvider`. Desde el paso 4 Eloquent no
      tiene dispatcher de eventos: dárselo con `Manager::setEventDispatcher()` antes de crear las conexiones.
      Arreglar el puente: `Dispatcher` le pasa un array a `EloquentEvent`, que espera un `Model`. Registrar
      `EloquentDataSource`, que hoy no se usa (las consultas SQL no llegan a Clockwork). Las cabeceras `X-Clockwork-*`
      se envían con `header()` después de emitir la respuesta, así que sin buffer de salida (`output_buffering=0`) no
      llegan y la extensión no ve la petición: añadirlas a la respuesta PSR antes de emitirla (middleware global). Al
      abrir `/__clockwork/app`, Clockwork copia su web a `<proyecto>/clockwork/web`: decidir la ruta (¿`var/`?) o
      servirla desde `vendor`.
- [ ] 6. `composer.json` (`suggest`, `require-dev`, `conflict`; quitar `nyholm/psr7`, que no se usa, y pasar
      `symfony/var-dumper` a `suggest`), job de CI que desinstala los plugins y corre los tests del núcleo, README
      y las descripciones de `.claude/agents/*.md`, que aún presentan Twig, Eloquent, Clockwork y Whoops como núcleo.
      La sección "Actualizar desde v1.0.3-alpha" debe recoger: ruta obligatoria en `Kernel` (1), `WhoopsProvider` (2),
      clave `debug` y errores 500 genéricos (2b), `TwigProvider`, el nuevo namespace de `EngineTemplate` y
      `Twig\Environment::class` en vez de `"twig"` (3), `EloquentProvider`, la ruta sqlite relativa al directorio
      de `config.yml` en vez de al directorio de trabajo y que el archivo sqlite ya no se crea solo, y que mysql usa
      el conector de Laravel (`set names utf8mb4`, sus opciones PDO) (4), y lo que añada el paso 5.

## Fase 3: features para APIs reales

- [ ] Validación integrada (sobre Valitron / `ValidRequest`) que responda 422 en JSON.
- [ ] Manejo de errores: HTML mediante plugin (el plugin HTML aportará su propia estrategia, porque `TouchStrategy`
      fuerza JSON en las respuestas que genera el router). Lo básico ya está desde el paso 2b de la Fase 2: 500
      genérico sin filtrar el mensaje y detalle con `debug`, también para el middleware que falla al construirse.
      Queda: registrar (log) las excepciones, porque hoy un 500 en producción no deja rastro; decidir el formato
      definitivo (¿`application/problem+json`?). Whoops solo ve los errores de fuera del router (arranque, emisión,
      `terminate`).
- [ ] 405 Method Not Allowed: verificar cómo se comporta hoy (hay un TODO en `Application::run()`) y la cabecera
      `Allow`.
- [ ] Bodies `application/x-www-form-urlencoded` y `multipart/form-data` en `Request`.
- [ ] Middleware registrado por alias del contenedor (hoy solo se aceptan nombres de clase).
- [ ] Sesiones, como plugin.

## Calidad

- [ ] Subir psalm de `errorLevel="7"` hacia 4–5: quedan 63 avisos de nivel info (tipos de retorno y de parámetros
      que faltan, etc.).

## Dependencias

- [ ] Pasar `illuminate/database` de la 10 (ya sin parches de seguridad) a una versión con soporte. Encaja con el
      plugin de Eloquent de la Fase 2.
- [ ] Pasar `symfony/yaml` y `symfony/var-dumper` de la 6 a la 7.
- [ ] Pasar `psr/http-message` a ^2.

## Decisiones pendientes

- [ ] **Esquema de versiones para la primera estable.** Hoy las versiones son `v1.0.N-alpha`. Para Composer, una
      `v1.0.0` estable quedaría *por debajo* de `v1.0.3-alpha`. La primera estable tiene que ser mayor que la última
      alpha (por ejemplo, `v1.0.N` con el mismo N, o `v1.1.0`).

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
