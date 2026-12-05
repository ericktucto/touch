# Roadmap de Touch

## Visión

Touch es un microframework PHP **API-first**: el núcleo resuelve contenedor, configuración y router para APIs JSON,
y todo lo demás (HTML/Twig, ORM, sesiones, debugging) se incorpora como **plugin o service provider**.

Sirve a tres propósitos a la vez, y cada decisión debe respetar los tres:

- **Mis propios proyectos**: tiene que resolver casos reales, empezando por APIs REST.
- **Librería pública**: estable, documentada y con versiones predecibles.
- **Aprendizaje y portafolio**: diseño claro y código que se pueda leer y defender.

## Fase actual: 1. Estabilizar el núcleo

**Objetivo:** que lo que Touch ya promete funcione de verdad para una API JSON, sin bugs conocidos y con una CI que
lo garantice. No hay features nuevas ni cambios de arquitectura.

**Alcance:** el núcleo (`Kernel`, `Config`, `Application`, `Router`, `Request`, `Response`, excepciones). Eloquent,
Twig y Clockwork solo reciben arreglos de seguridad o configuración, porque en la Fase 2 pasan a ser plugins y se
retrabajan ahí.

- [x] **Request desde globals**: conservar query params, cookies, archivos subidos y body parseado. Hoy se pierden
      al reconstruir el request, así que `Request::query()` siempre devuelve vacío (`src/Core/Factories/ServerRequest.php`).
- [x] **`Request::body()`**: que no consuma el stream y se pueda llamar más de una vez (`src/Http/Request.php`).
- [x] **Clockwork solo en local**: hoy Twig instancia Clockwork y eso registra las rutas `/__clockwork/*` también en
      `production` (`src/Core/Factories/Twig.php`, `src/Core/Factories/Clockwork.php`). Agregar un test que lo compruebe.
- [x] **Clave de vistas**: el código lee `views`, mientras que el README y `config.example.yml` dicen `view`. Unificar.
- [x] **PHP 8.4**: corregir los parámetros nullable implícitos en `src/Exceptions/*` (deprecados en 8.4). Además,
      `NotExistsConfig` ignora el mensaje que recibe: debe indicar la ruta del archivo que falta.
- [x] **Service providers rotos**: a `AbstractServiceProvider` le faltan los imports (da error fatal al cargarse) y
      `Kernel::build()` le pasa el builder a `boot()` cuando debería pasarle el contenedor. Arreglar solo eso; la API
      para registrar providers queda para la Fase 2.
- [x] **`RouteBuilder`**: es un esqueleto que no funciona y no se usa. Propuesta: eliminarlo junto con su interfaz.
- [x] **Tests del núcleo**: Config (archivo inexistente, `env` inválido, `definitions` mal formado), Response
      (status, headers, JSON desde un objeto) y 404 en una ruta inexistente.
- [x] **CI**: agregar phpcs, php-cs-fixer (`--dry-run`) y psalm al workflow, y dejar `src/` pasando los tres.
- [x] **README**: ejemplos que funcionen al copiarlos y pegarlos (`$app->route()`, grupos, `views`), con enfoque en
      APIs JSON.
- [x] **Middleware del router** (detectado durante la fase): el tercer parámetro de `group()` ignoraba los arrays y
      los nombres de clase no se resolvían con el contenedor. Ahora se aceptan una clase, una instancia o un array, se
      validan al registrarlos y se resuelven con PHP-DI al despachar.
- [ ] **Release**: publicar `v1.0.3-alpha`.

**Terminado cuando:** la CI esté en verde (phpunit, phpcs, php-cs-fixer y psalm), no quede ningún bug de esta lista
y el README esté verificado.

## Backlog

El orden se confirma al cerrar la Fase 1. Los service providers van primero porque el resto se apoya en ellos.

### Service providers y plugins

- [ ] API para registrar providers en el `Kernel` (por código y/o desde `config.yml`).
- [ ] Mover Eloquent, Twig, Clockwork y Whoops a providers, para que el núcleo quede con contenedor, config y router.
- [ ] Decidir si los plugins viven en este repo o en paquetes Composer separados.
- [ ] Puente Eloquent ↔ Clockwork: `Dispatcher` le pasa un array a `EloquentEvent`, que espera un `Model`. Arreglarlo
      y testear Eloquent y Twig dentro de sus plugins.
- [ ] `TouchStrategy` fuerza JSON en todas las respuestas, incluidos los errores. Que el plugin HTML aporte su propia
      estrategia.
- [ ] Revisar que `Kernel` adivine la ruta del proyecto con `debug_backtrace`. Preferir una ruta explícita.

### Features

- [ ] Validación integrada (sobre Valitron / `ValidRequest`) que responda 422 en JSON.
- [ ] Manejo de errores: JSON por defecto y HTML mediante plugin.
- [ ] 405 Method Not Allowed: verificar cómo se comporta hoy (hay un TODO en `Application::run()`) y la cabecera `Allow`.
- [ ] Sesiones, como plugin.
- [ ] Bodies `application/x-www-form-urlencoded` y `multipart/form-data` en `Request`.
- [ ] Middleware registrado por alias del contenedor (hoy solo se aceptan nombres de clase).

### Calidad

- [ ] Subir psalm de `errorLevel="7"` hacia 4–5: quedan 78 avisos de nivel info (tipos de retorno y de parámetros
      que faltan, etc.).

### Dependencias

- [ ] Pasar `illuminate/database` de la 10 (ya sin parches de seguridad) a una versión con soporte.
- [ ] Pasar `symfony/yaml` y `symfony/var-dumper` de la 6 a la 7.
- [ ] Quedarse con una sola implementación PSR-7: `nyholm/psr7` está declarado y no se usa.
- [ ] Pasar `psr/http-message` a ^2.
