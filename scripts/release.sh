#!/usr/bin/env bash
# Publica una version de Touch: crea un tag anotado y hace push (Packagist lo detecta solo).
set -euo pipefail

REPO_URL="https://github.com/ericktucto/touch"
PACKAGIST_URL="https://packagist.org/packages/ericktucto/touch"

usage() {
    cat <<USAGE
Uso: scripts/release.sh <version> [--dry-run] [--yes]

  <version>   vMAJOR.MINOR.PATCH con sufijo opcional -alpha, -beta o -rc
              (con o sin numero), p. ej. v1.0.4-alpha, v1.1.0-rc.1, v1.0.0
  --dry-run   valida y muestra el resumen, sin crear tag ni hacer push
  --yes       no pide confirmacion
  --help      muestra esta ayuda
USAGE
}

die() {
    echo "Error: $*" >&2
    exit 1
}

# version_gt A B: exit 0 si A > B segun version_compare() de PHP
version_gt() {
    php -r 'exit(version_compare($argv[1], $argv[2], ">") ? 0 : 1);' -- "${1#v}" "${2#v}"
}

version=""
dry_run=0
assume_yes=0
for arg in "$@"; do
    case "$arg" in
        --help | -h)
            usage
            exit 0
            ;;
        --dry-run) dry_run=1 ;;
        --yes | -y) assume_yes=1 ;;
        -*)
            usage >&2
            die "opcion desconocida: $arg"
            ;;
        *)
            [ -z "$version" ] || die "solo se admite una version"
            version="$arg"
            ;;
    esac
done

if [ -z "$version" ]; then
    usage >&2
    die "falta la version"
fi

cd "$(git rev-parse --show-toplevel)"

# 1. Formato
re='^v[0-9]+\.[0-9]+\.[0-9]+(-(alpha|beta|rc)([.]?[0-9]+)?)?$'
[[ "$version" =~ $re ]] || die "formato invalido '$version'. Esperado vMAJOR.MINOR.PATCH[-alpha|-beta|-rc[.N]]"

# 2. Rama
branch="$(git rev-parse --abbrev-ref HEAD)"
[ "$branch" = "main" ] || die "la rama actual es '$branch'; debe ser 'main'"

# 3. Arbol limpio
if [ -n "$(git status --porcelain --untracked-files=all)" ]; then
    git status --short >&2
    die "el arbol de trabajo no esta limpio (commitea o descarta los cambios)"
fi

# 4. Sincronia con origin
git fetch origin --tags || die "no se pudo hacer fetch de origin"
git rev-parse -q --verify refs/remotes/origin/main >/dev/null || die "no existe origin/main"
behind="$(git rev-list --count main..origin/main)"
[ "$behind" -eq 0 ] || die "main esta $behind commit(s) detras de origin/main; haz pull primero"

# 5. Tag inexistente (el fetch anterior ya trajo a local los tags de origin)
if git rev-parse -q --verify "refs/tags/$version" >/dev/null; then
    die "el tag $version ya existe (en local o en origin)"
fi
remote_tag="$(git ls-remote --tags origin "refs/tags/$version")" || die "no se pudo consultar origin"
[ -z "$remote_tag" ] || die "el tag $version ya existe en origin"

# 6. Version mayor que la ultima tag
last=""
while IFS= read -r t; do
    [ -n "$t" ] || continue
    if [ -z "$last" ] || version_gt "$t" "$last"; then
        last="$t"
    fi
done < <(git tag --list 'v*')

if [ -n "$last" ]; then
    version_gt "$version" "$last" || die "$version no es mayor que la ultima tag ($last)"
fi

# 7. Checks
export COMPOSER_PROCESS_TIMEOUT=0
echo "Ejecutando composer check..."
composer check || die "composer check fallo"

# Resumen
prerelease="no"
[[ "$version" == *-* ]] && prerelease="si"
if [ -n "$last" ]; then
    range="$last..HEAD"
else
    range="HEAD"
fi
log="$(git log --oneline "$range")"

echo
echo "==== Resumen ===="
echo "Version nueva : $version"
echo "Ultima tag    : ${last:-(ninguna)}"
echo "Prerelease    : $prerelease"
echo "Commits que entran:"
if [ -n "$log" ]; then
    echo "$log" | sed 's/^/  /'
else
    echo "  (ninguno)"
fi
echo

if [ "$dry_run" -eq 1 ]; then
    echo "Dry-run: no se crea tag ni se hace push."
    exit 0
fi

if [ "$assume_yes" -ne 1 ]; then
    read -r -p "Publicar $version? [y/N] " answer || answer=""
    case "$answer" in
        y | Y | yes | YES) ;;
        *)
            echo "Cancelado."
            exit 1
            ;;
    esac
fi

# Primero main: si falla, no queda un tag local huerfano que bloquee el siguiente intento.
git push origin main || die "fallo el push de main; no se creo ningun tag"
git tag -a "$version" -m "Release $version"
if ! git push origin "$version"; then
    echo "Error: fallo el push del tag $version. Reintenta con: git push origin $version" >&2
    exit 1
fi

echo
echo "Release $version publicada."
echo "Packagist: $PACKAGIST_URL"
echo "GitHub   : $REPO_URL/releases/tag/$version"
