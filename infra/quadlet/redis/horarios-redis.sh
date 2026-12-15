#!/bin/sh
# Arranque y salud de Redis de despliegue (spec 0.12 §6.3 y §6.8; OPEN-12-03 A). Dentro del contenedor. La contraseña es el
# secreto de Podman «horarios-redis», montado en /run/secrets/horarios-redis: no pasa por la línea de órdenes ni por el entorno.
#   serve    redis-server con la contraseña, sin persistencia (no es fuente de verdad, plan §7.1). Redis lee su configuración
#            de la entrada estándar; `exec` lo deja como PID 1 para que reciba las señales.
#   health   PING autenticado (REDISCLI_AUTH evita poner la contraseña en la orden).
set -eu
secret=/run/secrets/horarios-redis

[ -s "$secret" ] || { echo "horarios-redis.sh: falta el secreto horarios-redis." >&2; exit 1; }
password="$(cat "$secret")"

case "${1:-}" in
    serve)
        exec redis-server - <<CONFIG
requirepass ${password}
save ""
appendonly no
CONFIG
        ;;
    health)
        REDISCLI_AUTH="$password" redis-cli ping | grep -q PONG
        ;;
    *)
        echo "uso: horarios-redis.sh <serve|health>" >&2
        exit 64
        ;;
esac
