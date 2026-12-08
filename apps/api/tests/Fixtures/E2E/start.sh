#!/usr/bin/env bash
# Arranque de las APIs del E2E real (paso 0.7, DEC-30 a DEC-32; REQ-CORE-054). Se ejecuta desde apps/api.
#
# La SIEMBRA va aparte (`php tests/Fixtures/E2E/seed.php`, el único paso con DB_OWNER_* y DB_PLATFORM_*; en compose, el
# servicio `e2e-seed`) y deja el manifiesto. Este script solo lanza los procesos de API con el router
# tests/Fixtures/E2E/server.php y SE NIEGA a correr si recibe credenciales de owner o de plataforma (ADR-002 D1):
#   - A:    HORARIOS_E2E_ORGANIZATION_ID = ID interno de A  (puerto E2E_PORT_A)
#           y HORARIOS_E2E_ACTOR_USER_ID = usuario sintético que actúa (auditoría, paso 0.9); igual en B
#   - B:    HORARIOS_E2E_ORGANIZATION_ID = ID interno de B  (puerto E2E_PORT_B)
#   - sin variable (opcional, puerto E2E_PORT_NONE): la API que va detrás de la SPA; no tiene rutas de prueba.
#
# Entrada: APP_ENV=testing, E2E_MANIFEST (existente), E2E_PORT_A, E2E_PORT_B, E2E_PORT_NONE (opcional),
# E2E_ENV_DIR y E2E_TEST_HARNESS (solo tests), E2E_HOST (por defecto 127.0.0.1), E2E_FOREGROUND=1 (espera a los procesos; en CI, no).
# Los IDs internos salen del manifiesto, no de constantes de este script.
set -euo pipefail

: "${E2E_MANIFEST:?falta E2E_MANIFEST (ruta absoluta)}"
: "${E2E_PORT_A:?falta E2E_PORT_A}"
: "${E2E_PORT_B:?falta E2E_PORT_B}"
host="${E2E_HOST:-127.0.0.1}"
router="tests/Fixtures/E2E/server.php"

# Todo es relativo al script, no al directorio desde el que se lanza: la raíz de la API es tests/Fixtures/E2E/../../..
api_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
cd "$api_root"

for name in DB_OWNER_USERNAME DB_OWNER_PASSWORD DB_PLATFORM_USERNAME DB_PLATFORM_PASSWORD DB_RESOLVER_USERNAME DB_RESOLVER_PASSWORD; do
    if [ -n "${!name:-}" ]; then
        echo "start.sh: se niega a arrancar las APIs con ${name} en el entorno (solo la siembra las recibe)." >&2
        exit 1
    fi
done

# Laravel lee también `.env` y `.env.testing`: unas credenciales ahí llegarían a los procesos de API aunque el entorno
# esté limpio. Se rechazan sin mostrar valores: las variables DB_OWNER_*, DB_PLATFORM_* y DB_RESOLVER_*, cualquier valor
# `horarios_owner`/`horarios_platform`/`horarios_resolver` (p. ej. DB_USERNAME) y DB_URL (que lleva usuario y contraseña).
# Los ficheros se buscan en la raíz de la API. E2E_ENV_DIR solo lo aceptan los tests (APP_ENV=testing y
# E2E_TEST_HARNESS=1): en otro caso, un directorio alternativo sería una forma de esquivar esta comprobación.
env_dir="$api_root"
if [ -n "${E2E_ENV_DIR:-}" ]; then
    if [ "${APP_ENV:-}" != "testing" ] || [ "${E2E_TEST_HARNESS:-}" != "1" ]; then
        echo "start.sh: E2E_ENV_DIR solo se admite en los tests (APP_ENV=testing y E2E_TEST_HARNESS=1)." >&2
        exit 1
    fi
    env_dir="$E2E_ENV_DIR"
fi
for file in .env .env.testing; do
    path="${env_dir}/${file}"
    [ -f "$path" ] || continue
    if grep -Eq '^[[:space:]]*(export[[:space:]]+)?(DB_(OWNER|PLATFORM|RESOLVER)_|DB_URL[[:space:]]*=)' "$path" \
        || grep -Eq "^[^#]*=[[:space:]]*[\"']?horarios_(owner|platform|resolver)([^A-Za-z0-9_]|\$)" "$path"; then
        echo "start.sh: se niega a arrancar las APIs: ${file} define credenciales de owner o de plataforma, o DB_URL (solo la siembra las recibe)." >&2
        exit 1
    fi
done

if [ ! -s "$E2E_MANIFEST" ]; then
    echo "start.sh: no existe el manifiesto ${E2E_MANIFEST}: ejecuta antes la siembra (seed.php)." >&2
    exit 1
fi

# Campo de una organización del manifiesto: org_field <A|B> <campo>.
org_field() {
    php -r '$m = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR); echo $m["organizations"][$argv[2]][$argv[3]];' "$E2E_MANIFEST" "$1" "$2"
}

serve() {
    local port="$1"; shift
    env -u HORARIOS_E2E_ORGANIZATION_ID -u HORARIOS_E2E_ACTOR_USER_ID "$@" php -S "${host}:${port}" -t public "$router" &
}

serve "$E2E_PORT_A" HORARIOS_E2E_ORGANIZATION_ID="$(org_field A internalId)" HORARIOS_E2E_ACTOR_USER_ID="$(org_field A actorUserId)"
serve "$E2E_PORT_B" HORARIOS_E2E_ORGANIZATION_ID="$(org_field B internalId)" HORARIOS_E2E_ACTOR_USER_ID="$(org_field B actorUserId)"
if [ -n "${E2E_PORT_NONE:-}" ]; then
    serve "$E2E_PORT_NONE"
fi

if [ -n "${E2E_FOREGROUND:-}" ]; then
    wait
fi
