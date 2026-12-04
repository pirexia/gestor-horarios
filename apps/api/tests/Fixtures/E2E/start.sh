#!/usr/bin/env bash
# Arranque de las APIs del E2E real (paso 0.7, DEC-30 a DEC-32; REQ-CORE-054). Se ejecuta desde apps/api.
#
# La SIEMBRA va aparte (`php tests/Fixtures/E2E/seed.php`, el único paso con DB_OWNER_* y DB_PLATFORM_*; en compose, el
# servicio `e2e-seed`) y deja el manifiesto. Este script solo lanza los procesos de API con el router
# tests/Fixtures/E2E/server.php y SE NIEGA a correr si recibe credenciales de owner o de plataforma (ADR-002 D1):
#   - A:    HORARIOS_E2E_ORGANIZATION_ID = ID interno de A  (puerto E2E_PORT_A)
#   - B:    HORARIOS_E2E_ORGANIZATION_ID = ID interno de B  (puerto E2E_PORT_B)
#   - sin variable (opcional, puerto E2E_PORT_NONE): la API que va detrás de la SPA; no tiene rutas de prueba.
#
# Entrada: APP_ENV=testing, E2E_MANIFEST (existente), E2E_PORT_A, E2E_PORT_B, E2E_PORT_NONE (opcional),
# E2E_ENV_DIR (solo tests), E2E_HOST (por defecto 127.0.0.1), E2E_FOREGROUND=1 (espera a los procesos; en CI, no).
# Los IDs internos salen del manifiesto, no de constantes de este script.
set -euo pipefail

: "${E2E_MANIFEST:?falta E2E_MANIFEST}"
: "${E2E_PORT_A:?falta E2E_PORT_A}"
: "${E2E_PORT_B:?falta E2E_PORT_B}"
host="${E2E_HOST:-127.0.0.1}"
router="tests/Fixtures/E2E/server.php"

for name in DB_OWNER_USERNAME DB_OWNER_PASSWORD DB_PLATFORM_USERNAME DB_PLATFORM_PASSWORD; do
    if [ -n "${!name:-}" ]; then
        echo "start.sh: se niega a arrancar las APIs con ${name} en el entorno (solo la siembra las recibe)." >&2
        exit 1
    fi
done

# Laravel lee también `.env` y `.env.testing`: unas credenciales ahí llegarían a los procesos de API aunque el entorno
# esté limpio. Se rechazan sin mostrar valores. E2E_ENV_DIR (por defecto, el directorio actual) solo lo usan los tests.
env_dir="${E2E_ENV_DIR:-.}"
for file in .env .env.testing; do
    if [ -f "${env_dir}/${file}" ] && grep -Eq '^[[:space:]]*(export[[:space:]]+)?DB_(OWNER|PLATFORM)_' "${env_dir}/${file}"; then
        echo "start.sh: se niega a arrancar las APIs: ${file} define credenciales de owner o de plataforma (solo la siembra las recibe)." >&2
        exit 1
    fi
done

if [ ! -s "$E2E_MANIFEST" ]; then
    echo "start.sh: no existe el manifiesto ${E2E_MANIFEST}: ejecuta antes la siembra (seed.php)." >&2
    exit 1
fi

org_id() {
    php -r '$m = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR); echo $m["organizations"][$argv[2]]["internalId"];' "$E2E_MANIFEST" "$1"
}

serve() {
    local port="$1"; shift
    env -u HORARIOS_E2E_ORGANIZATION_ID "$@" php -S "${host}:${port}" -t public "$router" &
}

serve "$E2E_PORT_A" HORARIOS_E2E_ORGANIZATION_ID="$(org_id A)"
serve "$E2E_PORT_B" HORARIOS_E2E_ORGANIZATION_ID="$(org_id B)"
if [ -n "${E2E_PORT_NONE:-}" ]; then
    serve "$E2E_PORT_NONE"
fi

if [ -n "${E2E_FOREGROUND:-}" ]; then
    wait
fi
