#!/bin/sh
# Comprobación de contenido de las imágenes `prod` con su control positivo (REQ-CORE-050, REQ-CORE-938, REQ-CORE-940).
# Uso:
#   check-images.sh control <api|web>            solo el control positivo (sin Docker): el guion de contenido DEBE fallar
#                                                con código exacto 1 y nombrar cada hallazgo sembrado.
#   check-images.sh image <api|web> <imagen>     el control positivo y después la comprobación real dentro de la imagen.
# Variable opcional CHECK_PROD_IMAGE_SCRIPT: ruta del guion de contenido (solo para demostrar el sabotaje del control).
# POSIX puro, sin dependencias. No publica nada.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
mode="${1:?uso: check-images.sh <control|image> <api|web> [imagen]}"
target="${2:?uso: check-images.sh <control|image> <api|web> [imagen]}"

case "$target" in
    api) default_script="$here/api/check-prod-image.sh"; image_root=/var/www/html; marker="(DEC-43)" ;;
    web) default_script="$here/web/check-prod-image.sh"; image_root=/usr/share/nginx/html; marker="(REQ-CORE-938)" ;;
    *) echo "Destino desconocido: $target (api o web)" >&2; exit 2 ;;
esac
script="${CHECK_PROD_IMAGE_SCRIPT:-$default_script}"

control() {
    dir="$(mktemp -d)"
    trap 'rm -rf "$dir"' EXIT
    if [ "$target" = api ]; then
        mkdir -p "$dir/app" "$dir/tests" "$dir/.git"
        touch "$dir/.env" "$dir/.env.testing" "$dir/auth.json"
        expected="tests|.env|.env.testing|auth.json|.git"
    else
        mkdir -p "$dir/assets" "$dir/node_modules" "$dir/src" "$dir/.git"
        touch "$dir/index.html" "$dir/.env" "$dir/.env.production" "$dir/assets/app.js.map" "$dir/assets/Fuente.vue" "$dir/package.json"
        expected="node_modules|src|package.json|.git|.env|.env.production|assets/app.js.map|assets/Fuente.vue"
    fi
    status=0
    output="$(sh "$script" "$dir" 2>&1)" || status=$?
    echo "$output"
    if [ "$status" != 1 ]; then
        echo "Control positivo ($target): debía salir con código 1 y salió con $status" >&2
        exit 1
    fi
    old_ifs="$IFS"; IFS='|'
    for item in $expected; do
        IFS="$old_ifs"
        printf '%s\n' "$output" | grep -qF "contiene $item $marker" || {
            echo "Control positivo ($target): no detectó $item" >&2
            exit 1
        }
        IFS='|'
    done
    IFS="$old_ifs"
    rm -rf "$dir"
    trap - EXIT
    echo "Control positivo ($target): el guion de contenido falla ante el material sembrado."
}

control
[ "$mode" = image ] || exit 0

ref="${3:?uso: check-images.sh image <api|web> <imagen>}"
# Sin red: el guion corre código de la imagen construida y no necesita ninguna (solo lee ficheros).
docker run --rm --network none -v "$script:/check-prod-image.sh:ro" --entrypoint sh "$ref" /check-prod-image.sh "$image_root"
echo "La imagen $ref ($target) no lleva material de pruebas ni secretos."
