#!/bin/sh
# Runtime de contenedores de los guiones de desarrollo, E2E y CI (spec 0.12 §6.10; REQ-CORE-956; OPEN-12-14 A).
#
# Se CARGA con `. infra/lib/container-runtime.sh` (no se ejecuta). Resuelve `CONTAINER_RUNTIME` (por omisión `podman`), lo valida
# y define `ctr`, que invoca ese runtime. Un guion escribe `ctr run …` y no `podman run …`: así se puede sustituir el runtime
# (otro binario compatible, o un sustituto en las pruebas) sin tocar cada guion.
#   container_runtime_require   falla si el runtime no está instalado (se llama cuando el guion lo va a usar de verdad).
# QUADLET Y LOS GUIONES DE PRODUCCIÓN NO LA LEEN (skill contenedores-y-red): producción usa `podman` a secas y no depende de una
# variable de entorno. Primer consumidor: infra/smoke/humo-despliegue.sh.
#
# Solo acepta un nombre o una ruta sin espacios ni metacaracteres del shell: la variable se ejecuta como orden.
CONTAINER_RUNTIME="${CONTAINER_RUNTIME:-podman}"
case "$CONTAINER_RUNTIME" in
    '' | *[!A-Za-z0-9_./+-]*)
        echo "container-runtime.sh: CONTAINER_RUNTIME no es un nombre de orden válido." >&2
        return 1 2> /dev/null || exit 1
        ;;
esac
export CONTAINER_RUNTIME

ctr() {
    "$CONTAINER_RUNTIME" "$@"
}

container_runtime_require() {
    command -v "$CONTAINER_RUNTIME" > /dev/null 2>&1 || {
        echo "container-runtime.sh: no se encuentra el runtime «$CONTAINER_RUNTIME» (instala Podman o fija CONTAINER_RUNTIME)." >&2
        return 1
    }
}
