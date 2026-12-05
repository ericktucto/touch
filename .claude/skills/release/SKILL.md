---
name: release
description: Publicar una version nueva de Touch en Packagist (valida, crea el tag anotado y hace push). Uso /release <version>, p. ej. /release v1.0.4-alpha.
---

# Release de Touch

Publicar = hacer push de un tag `v*` a GitHub; Packagist se actualiza solo. No se puede deshacer limpiamente.
Nunca ejecutes la release real sin confirmacion explicita del usuario.

Pasos:

1. Si el usuario no dio la version, mira la ultima tag (`git tag --list 'v*'`), propon la siguiente
   (p. ej. `v1.0.3-alpha` -> `v1.0.4-alpha`) y pregunta cual usar.
2. Si la release cierra tareas o un hito de `TODO.md`, marcalas **antes** de publicar y propone un commit
   (`docs: prepare <version>`); el script exige el arbol limpio, asi que nada se edita despues de publicar.
3. Ejecuta `scripts/release.sh <version> --dry-run` y muestra el resumen (version, ultima tag, commits, prerelease).
   Si falla una validacion, explica el motivo y detente.
4. Pide confirmacion explicita al usuario para publicar `<version>` y espera su respuesta.
5. Solo con esa confirmacion, ejecuta `scripts/release.sh <version> --yes` e informa las URLs que imprime el script.
