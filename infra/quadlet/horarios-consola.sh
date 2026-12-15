#!/bin/sh
# Consola de plataforma en servidores (spec 0.12 §6.3; OPEN-12-11 A; REQ-CORE-949): el equivalente de `tools` de compose.
# Lanza UN contenedor efímero con la MISMA imagen por digest que la API (la de la unidad instalada), la red por nombre y SOLO
# horarios_platform y horarios_resolver; nunca horarios_owner. Acepta únicamente una LISTA CERRADA de órdenes artisan.
#   horarios-consola.sh <orden> [opciones…]     p. ej.  horarios-consola.sh organizations:purge-queue --organization=<public_id>
# Los comandos auditados dejan su fila en platform_audit_logs como en local. No lee CONTAINER_RUNTIME: producción usa podman.
# CONOCIDO (a resolver antes del humo de despliegue, entrega 5; ver el informe de la entrega 4): el entrypoint de la imagen
# clasifica por orden y trata como worker (veta las credenciales de plataforma) toda orden que no esté en su lista cerrada de
# consola, y roles:sync-templates necesita además horarios_owner, que esta consola no recibe (OPEN-12-11 A, REQ-CORE-949).
set -eu

dir="${HORARIOS_QUADLET_DIR:-${XDG_CONFIG_HOME:-$HOME/.config}/containers/systemd}"
env_file="$dir/entorno/aplicacion.env"
unit="$dir/horarios-api.container"

command="${1:-}"
case "$command" in
    queue:failed | queue:retry | queue:forget | queue:flush | organizations:purge-queue | roles:sync-templates) ;;
    '')
        echo "horarios-consola.sh: falta la orden. Admitidas: queue:failed, queue:retry, queue:forget, queue:flush, organizations:purge-queue, roles:sync-templates." >&2
        exit 64
        ;;
    *)
        echo "horarios-consola.sh: orden no admitida: $command (lista cerrada, REQ-CORE-949)." >&2
        exit 64
        ;;
esac
shift

for argument in "$@"; do
    case "$argument" in
        --env | --env=* | --database | --database=* | --connection | --connection=*)
            echo "horarios-consola.sh: opción no admitida: $argument (no se cambian entorno ni conexión)." >&2
            exit 64
            ;;
    esac
done

[ -r "$unit" ] || { echo "horarios-consola.sh: no se encuentra $unit (instala las unidades primero)." >&2; exit 1; }
[ -r "$env_file" ] || { echo "horarios-consola.sh: no se encuentra $env_file." >&2; exit 1; }
# Barrera de entorno (M4): el fichero de entorno instalado no puede traer credenciales de roles privilegiados ni variables de cliente de
# PostgreSQL (pisarían los roles de la conexión, REQ-CORE-932). Se comprueba ANTES de lanzar nada. Una línea comentada no cuenta.
# Para las unidades migrate y roles-sync no hay barrera equivalente: Quadlet no ejecuta comprobaciones previas sin ExecStartPre (vetado
# por quadlet-lint) y comparten el mismo fichero; las cubre quadlet-lint sobre la plantilla (Q7) y este guion, y las revisa el humo.
if grep -Eq '^[[:space:]]*(export[[:space:]]+)?(DB_(OWNER|PLATFORM|RESOLVER)_|DB_UR[L]|PG|POSTGRES_)' "$env_file"; then
    echo "horarios-consola.sh: $env_file contiene credenciales de rol de la base de datos o variables de cliente de PostgreSQL: llegan solo como secretos de Podman." >&2
    exit 1
fi
image="$(sed -n 's/^Image=//p' "$unit" | head -n 1)"
case "$image" in
    *@sha256:0000000000000000000000000000000000000000000000000000000000000000)
        echo "horarios-consola.sh: la unidad de la API aún lleva el marcador de digest; instala la imagen real." >&2
        exit 1
        ;;
    *@sha256:*) ;;
    *)
        echo "horarios-consola.sh: la imagen de la API no va por digest: $image." >&2
        exit 1
        ;;
esac

terminal=
if [ -t 0 ] && [ -t 1 ]; then terminal=-it; fi

# shellcheck disable=SC2086  # $terminal es vacío o -it
exec podman run --rm $terminal \
    --network horarios-net \
    --security-opt no-new-privileges --cap-drop ALL \
    --tmpfs /var/www/html/bootstrap/cache:rw,nosuid,nodev,uid=33,gid=33,mode=0700 \
    --env-file "$env_file" \
    -e APP_DEBUG=false -e LOG_CHANNEL=stderr \
    -e DB_CONNECTION=pgsql -e DB_HOST=horarios-postgres -e DB_PORT=5432 -e DB_DATABASE=horarios \
    -e DB_USERNAME=horarios_app -e DB_SSLMODE=require \
    -e CACHE_STORE=redis -e CACHE_PREFIX=horarios -e QUEUE_CONNECTION=database \
    -e REDIS_HOST=horarios-redis -e REDIS_PORT=6379 \
    -e DB_PLATFORM_USERNAME=horarios_platform -e DB_RESOLVER_USERNAME=horarios_resolver \
    --secret horarios-app-key,type=env,target=APP_KEY \
    --secret horarios-db-platform,type=env,target=DB_PLATFORM_PASSWORD \
    --secret horarios-db-resolver,type=env,target=DB_RESOLVER_PASSWORD \
    "$image" php artisan "$command" "$@"
