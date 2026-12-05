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

Fase 2: núcleo mínimo con plugins (sección siguiente).

## Fase 2: núcleo mínimo con plugins

**Objetivo:** que el núcleo quede con contenedor, config y router, y que lo demás se active registrando un provider.

**Terminado cuando:** una API JSON funcione sin Eloquent, Twig ni Clockwork instalados; cada plugin se active con su
provider y tenga sus propios tests; y la CI siga en verde.

- [ ] API para registrar providers en el `Kernel` (por código y/o desde `config.yml`).
- [ ] Decidir si los plugins viven en este repo o en paquetes Composer separados.
- [ ] Mover Eloquent, Twig, Clockwork y Whoops a providers.
- [ ] Puente Eloquent ↔ Clockwork: `Dispatcher` le pasa un array a `EloquentEvent`, que espera un `Model`. Arreglarlo
      y testear Eloquent y Twig dentro de sus plugins.
- [ ] `TouchStrategy` fuerza JSON en todas las respuestas, incluidos los errores. Que el plugin HTML aporte su propia
      estrategia.
- [ ] `Kernel` adivina la ruta del proyecto con `debug_backtrace`. Preferir una ruta explícita.

## Fase 3: features para APIs reales

- [ ] Validación integrada (sobre Valitron / `ValidRequest`) que responda 422 en JSON.
- [ ] Manejo de errores: JSON por defecto y HTML mediante plugin.
- [ ] 405 Method Not Allowed: verificar cómo se comporta hoy (hay un TODO en `Application::run()`) y la cabecera `Allow`.
- [ ] Bodies `application/x-www-form-urlencoded` y `multipart/form-data` en `Request`.
- [ ] Middleware registrado por alias del contenedor (hoy solo se aceptan nombres de clase).
- [ ] Sesiones, como plugin.

## Calidad

- [ ] Subir psalm de `errorLevel="7"` hacia 4–5: quedan 78 avisos de nivel info (tipos de retorno y de parámetros
      que faltan, etc.).

## Dependencias

- [ ] Pasar `illuminate/database` de la 10 (ya sin parches de seguridad) a una versión con soporte. Encaja con el
      plugin de Eloquent de la Fase 2.
- [ ] Pasar `symfony/yaml` y `symfony/var-dumper` de la 6 a la 7.
- [ ] Quedarse con una sola implementación PSR-7: `nyholm/psr7` está declarado y no se usa.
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
