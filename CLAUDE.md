# Touch

## Dirección del proyecto
- Microframework API-first (JSON) con núcleo mínimo; HTML, ORM, sesiones y debugging llegan como plugins/service providers.
- Objetivos, hitos, fase actual y pendientes: `TODO.md`. Al completar una tarea, márcala ahí.

## Flujo de trabajo con subagentes
- Sesión principal (Opus): planificación, arquitectura, debugging difícil, refactors grandes. Divide el trabajo y delega.
- `coder` (Sonnet): implementa tareas ya definidas (código + tests).
- `reviewer` (Haiku): revisa los cambios de `coder` y lee/localiza código. Solo lectura.
Ciclo: Opus planifica → coder implementa → reviewer revisa → Opus decide.
Cambios triviales pueden hacerse sin delegar.

## Comandos
- Todo (lo mismo que exige la CI): `composer check`
- Tests: `composer test` · phpcs: `composer lint:php` · formato: `composer cs:check` / `composer fix:php` · psalm: `composer analyse`
- Publicar versión: skill `/release <versión>` o `composer release -- vX.Y.Z` (valida, crea tag anotado y hace push; Packagist se actualiza solo desde GitHub). Nunca sin confirmación del usuario.
- php-cs-fixer (PER-CS) es la fuente de verdad del formato; phpcs.xml excluye los sniffs de PSR-12 que lo contradicen.
