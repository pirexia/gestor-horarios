#!/usr/bin/env bash
# Arranque de las APIs del E2E real (paso 0.7, DEC-30 a DEC-32; REQ-CORE-054). Se ejecuta desde apps/api.
#
#   1. Siembra (UNICO paso con DB_OWNER_* y DB_PLATFORM_*): migra desde cero y escribe el manifiesto.
#   2. Lanza los procesos de API con el router de tests/Fixtures/E2E/server.php, SIN credenciales de owner ni platform:
#        - A:    HORARIOS_E2E_ORGANIZATION_ID = ID interno de A  (puerto E2E_PORT_A)
#        - B:    HORARIOS_E2E_ORGANIZATION_ID = ID interno de B  (puerto E2E_PORT_B)
#        - sin variable (opcional, puerto E2E_PORT_NONE): la API que va detras de la SPA; no tiene rutas de prueba.
#
# Entrada: APP_ENV=testing, DB_DATABASE (termina en _test o _e2e), E2E_MANIFEST, E2E_PORT_A, E2E_PORT_B,
# E2E_PORT_NONE (opcional), E2E_HOST (por defecto 127.0.0.1), E2E_FOREGROUND=1 (espera a los procesos; en CI, no).
# Los IDs internos salen del manifiesto, no de constantes de este script.
set -euo pipefail

: "${E2E_MANIFEST:?falta E2E_MANIFEST}"
: "${E2E_PORT_A:?falta E2E_PORT_A}"
: "${E2E_PORT_B:?falta E2E_PORT_B}"
host="${E2E_HOST:-127.0.0.1}"
router="tests/Fixtures/E2E/server.php"

php tests/Fixtures/E2E/seed.php

org_id() {
    php -r '$m = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR); echo $m["organizations"][$argv[2]]["internalId"];' "$E2E_MANIFEST" "$1"
}

# Procesos de API: sin credenciales de owner ni de plataforma (ADR-002 D1).
serve() {
    local port="$1"; shift
    env -u DB_OWNER_USERNAME -u DB_OWNER_PASSWORD -u DB_PLATFORM_USERNAME -u DB_PLATFORM_PASSWORD -u HORARIOS_E2E_ORGANIZATION_ID \
        "$@" php -S "${host}:${port}" -t public "$router" &
}

serve "$E2E_PORT_A" HORARIOS_E2E_ORGANIZATION_ID="$(org_id A)"
serve "$E2E_PORT_B" HORARIOS_E2E_ORGANIZATION_ID="$(org_id B)"
if [ -n "${E2E_PORT_NONE:-}" ]; then
    serve "$E2E_PORT_NONE"
fi

if [ -n "${E2E_FOREGROUND:-}" ]; then
    wait
fi
