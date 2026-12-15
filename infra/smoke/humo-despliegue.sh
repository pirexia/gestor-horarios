#!/bin/sh
# Humo de despliegue: E2E real del paso 0.12 (spec 0.12 §6.5, §6.6, §6.10, §9 y §11; REQ-CORE-936 (parte E2E), 952, 953 y 954;
# OPEN-12-01 B, OPEN-12-05 A, OPEN-12-14 A). Arranca con Podman, en el runner, las imágenes `prod` del PR con los MISMOS parámetros
# que las unidades Quadlet de infra/quadlet (no usa systemd), y las prueba con Playwright por el punto de entrada (Traefik).
#
# Qué hace, en orden:
#   1. red por nombre y secretos de Podman SINTÉTICOS (aleatorios, ≥16 caracteres), creados por ENTRADA ESTÁNDAR: ningún valor en
#      la línea de órdenes ni en el registro (se enmascaran en GitHub y al final se comprueba con grep que no aparecen);
#   2. postgres (con infra/postgres/init-roles.sh) y redis; migraciones (owner) y roles-sync como en la matriz §6.4, dos veces
#      (idempotencia); organización sintética; api, worker, planificador, web y punto de entrada;
#   3. Playwright (--project=humo): CSP, cabeceras, mismo origen (REQ-CORE-935/936/937);
#   4. resiliencia: reinicio de la API (la web sigue y la API vuelve sola) y de PostgreSQL (la API reconecta);
#   5. guardas: la API (y el worker) no sirven con DB_OWNER_*, APP_DEBUG, sslmode=prefer… y migrate en production exige 19.1;
#   6. rotación de la contraseña de horarios_app (REQ-CORE-954) y reversión a la imagen API anterior de GHCR (REQ-CORE-953).
#
# Las unidades se LEEN (unit_args): variables, secretos, capacidades, tmpfs, volúmenes y salud salen de ellas; una clave que el guion no
# sabe traducir lo rompe en cerrado (no se duplica en silencio). Divergencias admitidas y únicas: prefijo horarios-smoke- en
# contenedores, red, volúmenes y secretos (con el nombre de la unidad como alias de red, para que las referencias por nombre valgan);
# imágenes de la aplicación (las construidas en el job); fichero de entorno generado; el puerto publicado del punto de entrada
# (la unidad no publica ninguno: lo fija el 0.13); sin política de reinicio de systemd.
#
# Seguridad de lo que toca: SOLO recursos con prefijo horarios-smoke- (todo borrado pasa por smoke_destroy_*, que lo exige).
# Sin «compose down» ni borrados masivos. NO es el despliegue de producción: producción no lo ejecuta.
#
# Uso:  sh infra/smoke/humo-despliegue.sh [run]        humo completo (por omisión)
#       sh infra/smoke/humo-despliegue.sh limpiar      borra los recursos horarios-smoke-
#       sh infra/smoke/humo-despliegue.sh args <unidad> [opciones…]   traducción de una unidad a `podman run` (para pruebas)
# Variables: HUMO_IMAGE_API, HUMO_IMAGE_WEB (imágenes construidas en el job), HUMO_PORT (puerto local del punto de entrada),
#   HUMO_GHCR_TOKEN y HUMO_GHCR_USUARIO (lectura de GHCR), HUMO_COMMIT_BASE (commit del que se busca la imagen previa),
#   HUMO_PRIMERA_VERSION=1 (primer arranque explícito: sin imagen previa, la reversión queda SIN VERIFICAR en vez de fallar),
#   HUMO_PODMAN_MIN_MAJOR, CONTAINER_RUNTIME (infra/lib/container-runtime.sh).
set -eu
LC_ALL=C
export LC_ALL

self_dir="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$self_dir/../.." && pwd)"
self="$self_dir/$(basename "$0")"
# shellcheck source=../lib/container-runtime.sh
. "$repo/infra/lib/container-runtime.sh"

quadlet_dir="${HUMO_QUADLET_DIR:-$repo/infra/quadlet}"
web_dir="${HUMO_WEB_DIR:-$repo/apps/web}"
HUMO_IMAGE_API="${HUMO_IMAGE_API:-localhost/horarios-smoke-api:humo}"
HUMO_IMAGE_WEB="${HUMO_IMAGE_WEB:-localhost/horarios-smoke-web:humo}"
HUMO_PORT="${HUMO_PORT:-18080}"
HUMO_ENV_FILE="${HUMO_ENV_FILE:-/nonexistent/aplicacion.env}"
UNIT_NAME_SUFFIX=''
REVERSION='no ejecutada'

NET='horarios-smoke-net'
PG='horarios-smoke-postgres'
API='horarios-smoke-api'
WORKER='horarios-smoke-worker'
SCHEDULER='horarios-smoke-scheduler'
WEB='horarios-smoke-web'
ENTRADA='horarios-smoke-entrada'
TLS_VOLUME='horarios-smoke-postgres-tls'
ORG_ID=101
ORG_PUBLIC_ID='01k00000000000000000000101'

say() {
    printf '== %s\n' "$*"
}

die() {
    printf 'humo-despliegue: %s\n' "$*" >&2
    exit 1
}

# ---------------------------------------------------------------------------------------------------------------------------------
# Nombres y borrado: SOLO horarios-smoke-. Todo borrado de un recurso pasa por una función smoke_destroy_*.
# ---------------------------------------------------------------------------------------------------------------------------------
smoke_name() {
    case "$1" in
        horarios-smoke-*) printf '%s' "$1" ;;
        horarios-*) printf 'horarios-smoke-%s' "${1#horarios-}" ;;
        *) die "nombre fuera de la convención horarios-: «$1»" ;;
    esac
}

require_smoke() {
    case "$1" in
        horarios-smoke-?*) ;;
        *) die "se niega a tocar «$1»: el humo solo gestiona recursos con prefijo horarios-smoke-" ;;
    esac
}

smoke_destroy_container() {
    for sdc_name in "$@"; do
        require_smoke "$sdc_name"
        ctr rm --force --ignore --time 10 "$sdc_name" > /dev/null 2>&1 || true
    done
}

smoke_destroy_secret() {
    for sds_name in "$@"; do
        require_smoke "$sds_name"
        ctr secret rm "$sds_name" > /dev/null 2>&1 || true
    done
}

smoke_destroy_volume() {
    for sdv_name in "$@"; do
        require_smoke "$sdv_name"
        ctr volume rm --force "$sdv_name" > /dev/null 2>&1 || true
    done
}

smoke_destroy_network() {
    for sdn_name in "$@"; do
        require_smoke "$sdn_name"
        ctr network rm --force "$sdn_name" > /dev/null 2>&1 || true
    done
}

# Limpieza: enumera y borra SOLO lo que empieza por horarios-smoke- (el filtro es una primera barrera; require_smoke, la segunda).
smoke_cleanup() {
    for scl_name in $(ctr ps --all --format '{{.Names}}' 2> /dev/null || true); do
        case "$scl_name" in horarios-smoke-?*) smoke_destroy_container "$scl_name" ;; esac
    done
    for scl_name in $(ctr secret ls --format '{{.Name}}' 2> /dev/null || true); do
        case "$scl_name" in horarios-smoke-?*) smoke_destroy_secret "$scl_name" ;; esac
    done
    for scl_name in $(ctr volume ls --format '{{.Name}}' 2> /dev/null || true); do
        case "$scl_name" in horarios-smoke-?*) smoke_destroy_volume "$scl_name" ;; esac
    done
    smoke_destroy_network "$NET"
}

# ---------------------------------------------------------------------------------------------------------------------------------
# Traducción de una unidad Quadlet a «podman run» (la fuente de verdad son las unidades, no este guion).
# ---------------------------------------------------------------------------------------------------------------------------------
# Entrecomilla un argumento para `eval` (comillas simples; las simples interiores se escapan).
q() {
    printf "'"
    printf '%s' "$1" | sed "s/'/'\\\\''/g"
    printf "'"
}

# Líneas de la sección [Container] sin comentarios ni vacías.
container_section() {
    sed -n '/^\[Container\]/,/^\[/{/^\[/d;/^[[:space:]]*#/d;/^[[:space:]]*$/d;p;}' "$1"
}

unit_value() {
    container_section "$2" | sed -n "s/^$1=//p" | head -n 1
}

unit_file() {
    printf '%s/horarios-%s.container' "$quadlet_dir" "$1"
}

unit_container_name() {
    smoke_name "$(unit_value ContainerName "$(unit_file "$1")")"
}

ua_opt() {
    ua_opts="$ua_opts $(q "$1")"
}

# Todo nombre de contenedor, secreto o volumen de una unidad empieza por horarios- (D-28); si no, no se traduce.
ua_require_prefix() {
    case "$1" in
        horarios-?*) ;;
        *)
            echo "humo-despliegue: nombre fuera de la convención horarios-: «$1»" >&2
            exit 1
            ;;
    esac
}

# unit_args <fichero.container> [opciones extra de «podman run»…]  ->  una línea lista para `eval "set -- $línea"`.
# Siempre en un subproceso ($(…)): un fallo termina con exit 1 sin afectar al llamador, que debe comprobar el estado.
unit_args() {
    ua_file="$1"
    shift
    [ -r "$ua_file" ] || {
        echo "humo-despliegue: no se puede leer la unidad $ua_file" >&2
        exit 1
    }
    ua_name=''
    ua_image=''
    ua_network=''
    ua_exec=''
    ua_opts=''
    ua_section="$(mktemp)"
    container_section "$ua_file" > "$ua_section"
    while IFS= read -r ua_line; do
        ua_key="${ua_line%%=*}"
        ua_value="${ua_line#*=}"
        case "$ua_key" in
            ContainerName)
                ua_require_prefix "$ua_value"
                ua_name="$ua_value"
                ;;
            Image) ua_image="$ua_value" ;;
            Network)
                [ "$ua_value" = horarios-net ] || {
                    echo "humo-despliegue: Network=$ua_value no es horarios-net (Q3)" >&2
                    exit 1
                }
                ua_network="$NET"
                ;;
            EnvironmentFile)
                [ "$ua_value" = entorno/aplicacion.env ] || {
                    echo "humo-despliegue: EnvironmentFile=$ua_value no es entorno/aplicacion.env" >&2
                    exit 1
                }
                ua_opt --env-file
                ua_opt "$HUMO_ENV_FILE"
                ;;
            Environment)
                ua_opt --env
                ua_opt "$ua_value"
                ;;
            Secret)
                case "$ua_value" in
                    *,*) ua_secret_name="${ua_value%%,*}"; ua_secret_rest="${ua_value#*,}" ;;
                    *) ua_secret_name="$ua_value"; ua_secret_rest="target=$ua_value" ;;
                esac
                ua_require_prefix "$ua_secret_name"
                ua_opt --secret
                ua_opt "$(smoke_name "$ua_secret_name"),$ua_secret_rest"
                ;;
            Tmpfs)
                ua_opt --tmpfs
                ua_opt "$ua_value"
                ;;
            Volume)
                ua_vol_src="${ua_value%%:*}"
                ua_vol_rest="${ua_value#*:}"
                case "$ua_vol_src" in
                    ./postgres/*) ua_vol_src="$repo/infra/postgres/${ua_vol_src#./postgres/}" ;;
                    ./*) ua_vol_src="$quadlet_dir/${ua_vol_src#./}" ;;
                    /* | %* | .*) echo "humo-despliegue: volumen con ruta no admitida: $ua_value" >&2; exit 1 ;;
                    *)
                        ua_require_prefix "$ua_vol_src"
                        ua_vol_src="$(smoke_name "$ua_vol_src")"
                        ;;
                esac
                ua_opt --volume
                ua_opt "$ua_vol_src:$ua_vol_rest"
                ;;
            User)
                ua_opt --user
                ua_opt "$ua_value"
                ;;
            Exec) ua_exec="$ua_value" ;;
            HealthCmd)
                ua_opt --health-cmd
                ua_opt "$ua_value"
                ;;
            HealthInterval)
                ua_opt --health-interval
                ua_opt "$ua_value"
                ;;
            HealthTimeout)
                ua_opt --health-timeout
                ua_opt "$ua_value"
                ;;
            HealthRetries)
                ua_opt --health-retries
                ua_opt "$ua_value"
                ;;
            HealthStartPeriod)
                ua_opt --health-start-period
                ua_opt "$ua_value"
                ;;
            Notify) ;; # Notify=healthy es de systemd: aquí la salud se espera con «healthcheck run»
            NoNewPrivileges)
                if [ "$ua_value" = true ]; then
                    ua_opt --security-opt
                    ua_opt no-new-privileges
                fi
                ;;
            DropCapability)
                for ua_cap in $ua_value; do
                    ua_opt --cap-drop
                    ua_opt "$ua_cap"
                done
                ;;
            AddCapability)
                for ua_cap in $ua_value; do
                    ua_opt --cap-add
                    ua_opt "$ua_cap"
                done
                ;;
            *)
                echo "humo-despliegue: clave sin traducción en $ua_file: «$ua_key». Añádela al humo (y a su prueba) o el humo diverge de la unidad." >&2
                exit 1
                ;;
        esac
    done < "$ua_section"
    rm -f "$ua_section"

    [ -n "$ua_name" ] || {
        echo "humo-despliegue: la unidad $ua_file no tiene ContainerName" >&2
        exit 1
    }
    case "$ua_image" in
        *gestor-horarios-api@sha256:0000000000000000000000000000000000000000000000000000000000000000) ua_resolved="$HUMO_IMAGE_API" ;;
        *gestor-horarios-web@sha256:0000000000000000000000000000000000000000000000000000000000000000) ua_resolved="$HUMO_IMAGE_WEB" ;;
        *gestor-horarios-*)
            echo "humo-despliegue: la imagen de la aplicación en $ua_file no lleva el marcador de digest: $ua_image" >&2
            exit 1
            ;;
        *)
            printf '%s' "$ua_image" | grep -Eq '@sha256:[0-9a-f]{64}$' || {
                echo "humo-despliegue: imagen sin digest en $ua_file: $ua_image (Q6)" >&2
                exit 1
            }
            ua_resolved="$ua_image"
            ;;
    esac
    case "$ua_exec" in
        *\"* | *\'* | *\\* | *\$* | *\`*)
            echo "humo-despliegue: Exec con comillas o expansiones en $ua_file; el humo no las interpreta (cambia la unidad o el humo)." >&2
            exit 1
            ;;
    esac

    ua_final="--name $(q "$(smoke_name "$ua_name")${UNIT_NAME_SUFFIX}")"
    if [ -n "$ua_network" ]; then
        ua_final="$ua_final --network $(q "$ua_network")"
        # Sin sufijo (la instancia real) el nombre de la unidad es también el alias: las referencias por nombre valen igual.
        [ -n "$UNIT_NAME_SUFFIX" ] || ua_final="$ua_final --network-alias $(q "$ua_name")"
    fi
    ua_final="$ua_final$ua_opts"
    for ua_extra in "$@"; do
        ua_final="$ua_final $(q "$ua_extra")"
    done
    ua_final="$ua_final $(q "$ua_resolved")"
    set -f
    for ua_word in $ua_exec; do
        ua_final="$ua_final $(q "$ua_word")"
    done
    set +f
    printf '%s\n' "$ua_final"
}

start_unit() {
    su_short="$1"
    shift
    su_line="$(unit_args "$(unit_file "$su_short")" "$@")" || die "no se pudo traducir la unidad horarios-$su_short"
    eval "set -- $su_line"
    ctr run --detach --replace "$@" > /dev/null
}

# Unidad de un solo uso: en primer plano, con su salida en ONESHOT_OUT; devuelve su código de salida.
run_oneshot() {
    ro_short="$1"
    shift
    ro_line="$(unit_args "$(unit_file "$ro_short")" "$@")" || die "no se pudo traducir la unidad horarios-$ro_short"
    ro_name="$(unit_container_name "$ro_short")${UNIT_NAME_SUFFIX}"
    eval "set -- $ro_line"
    ro_status=0
    ONESHOT_OUT="$(ctr run --replace "$@" 2>&1)" || ro_status=$?
    printf '%s\n' "$ONESHOT_OUT"
    smoke_destroy_container "$ro_name"
    return "$ro_status"
}

recreate_unit() {
    smoke_destroy_container "$(unit_container_name "$1")"
    start_unit "$@"
}

# ---------------------------------------------------------------------------------------------------------------------------------
# Secretos sintéticos: por entrada estándar, enmascarados y vigilados.
# ---------------------------------------------------------------------------------------------------------------------------------
gen_hex() {
    openssl rand -hex 16
}

gen_app_key() {
    printf 'base64:%s' "$(openssl rand -base64 32)"
}

secret_value_ok() {
    [ "${#1}" -ge 16 ] || die "valor de secreto de menos de 16 caracteres (regla de init-roles.sh)"
}

# Registra el valor para la comprobación final del registro y lo enmascara en GitHub. El comando de enmascarado va al fd 3 (la
# salida original del job), no a la tubería que se vigila.
mask_value() {
    secret_value_ok "$1"
    printf '%s\n' "$1" >> "$HUMO_WORK/patrones"
    if [ "${GITHUB_ACTIONS:-}" = true ] && { true >&3; } 2> /dev/null; then
        printf '::add-mask::%s\n' "$1" >&3
    fi
}

# make_secret <nombre corto de la unidad, p. ej. db-app> <valor>. El valor viaja por entrada estándar, nunca por argumentos.
make_secret() {
    ms_name="horarios-smoke-$1"
    mask_value "$2"
    smoke_destroy_secret "$ms_name"
    printf '%s' "$2" | ctr secret create "$ms_name" - > /dev/null
}

# Comprueba que ningún valor registrado aparece en el registro. No imprime el valor. Estado 1 = fuga.
verify_log_clean() {
    [ -s "$1" ] || {
        echo "humo-despliegue: sin valores registrados: no se puede comprobar el registro." >&2
        return 2
    }
    if grep -Fq -f "$1" "$2"; then
        return 1
    fi
    return 0
}

# ---------------------------------------------------------------------------------------------------------------------------------
# Utilidades de espera y consulta
# ---------------------------------------------------------------------------------------------------------------------------------
wait_healthy() {
    wh_name="$1"
    wh_limit="${2:-180}"
    wh_i=0
    while [ "$wh_i" -lt "$wh_limit" ]; do
        if ctr healthcheck run "$wh_name" > /dev/null 2>&1; then
            return 0
        fi
        wh_state="$(ctr inspect --format '{{.State.Status}}' "$wh_name" 2> /dev/null || echo missing)"
        case "$wh_state" in
            exited | stopped | dead | missing)
                echo "humo-despliegue: $wh_name está «$wh_state»; sus últimas líneas:" >&2
                ctr logs --tail 30 "$wh_name" >&2 2> /dev/null || true
                return 1
                ;;
        esac
        sleep 2
        wh_i=$((wh_i + 2))
    done
    echo "humo-despliegue: $wh_name no está sano tras ${wh_limit}s; sus últimas líneas:" >&2
    ctr logs --tail 30 "$wh_name" >&2 2> /dev/null || true
    return 1
}

wait_http() {
    wp_url="$1"
    wp_limit="${2:-90}"
    wp_i=0
    while [ "$wp_i" -lt "$wp_limit" ]; do
        if curl -fs -o /dev/null --max-time 5 "$wp_url" 2> /dev/null; then
            return 0
        fi
        sleep 2
        wp_i=$((wp_i + 2))
    done
    return 1
}

wait_postgres_tcp() {
    wpt_i=0
    while [ "$wpt_i" -lt "${1:-180}" ]; do
        # Por TCP: durante la inicialización solo escucha el socket y esta comprobación aún falla (a diferencia del «pg_isready» de la unidad).
        if ctr exec "$PG" pg_isready -q -h 127.0.0.1 -U horarios -d horarios > /dev/null 2>&1; then
            return 0
        fi
        sleep 2
        wpt_i=$((wpt_i + 2))
    done
    echo "humo-despliegue: PostgreSQL no acepta conexiones por TCP." >&2
    ctr logs --tail 30 "$PG" >&2 2> /dev/null || true
    return 1
}

sql() {
    ctr exec "$PG" psql -U horarios -d horarios -v ON_ERROR_STOP=1 -tAq -c "$1"
}

entry_url() {
    printf 'http://127.0.0.1:%s' "$HUMO_PORT"
}

run_playwright() {
    say "Playwright contra el punto de entrada ($1)"
    (
        cd "$web_dir"
        HUMO_URL="$(entry_url)" E2E_HUMO=1 npx --no-install playwright test --project=humo
    ) || die "Playwright falló ($1)"
}

# Nombres (no valores) de las variables del proceso 1 del contenedor: el entorno de arranque, con los secretos de tipo env incluidos.
proc_env_names() {
    ctr exec "$1" sh -c 'tr "\0" "\n" < /proc/1/environ | cut -d= -f1'
}

assert_env() {
    # assert_env <contenedor> "<nombres que deben estar>" "<nombres que no deben estar>"
    ae_names="$(proc_env_names "$1")" || die "no se pudo leer el entorno de $1"
    for ae_have in $2; do
        printf '%s\n' "$ae_names" | grep -qx "$ae_have" || die "$1 debería tener la variable $ae_have (si falta, esta comprobación sería vacía)"
    done
    for ae_not in $3; do
        if printf '%s\n' "$ae_names" | grep -qx "$ae_not"; then
            die "$1 NO debe recibir $ae_not (REQ-CORE-947, ADR-002 §2, D-50)"
        fi
    done
}

proc_status_field() {
    ctr exec "$1" sh -c "grep -E '^$2:' /proc/1/status" | sed 's/^[A-Za-z]*:[[:space:]]*//'
}

assert_caps() {
    # assert_caps <contenedor> <CapBnd esperado>
    ac_bnd="$(proc_status_field "$1" CapBnd)" || die "no se pudo leer CapBnd de $1"
    [ "$ac_bnd" = "$2" ] || die "$1: CapBnd=$ac_bnd, esperado $2 (capacidades de la unidad)"
    ac_nnp="$(proc_status_field "$1" NoNewPrivs)" || die "no se pudo leer NoNewPrivs de $1"
    [ "$ac_nnp" = 1 ] || die "$1: NoNewPrivs=$ac_nnp, esperado 1 (NoNewPrivileges de la unidad)"
}

# ---------------------------------------------------------------------------------------------------------------------------------
# Preparación
# ---------------------------------------------------------------------------------------------------------------------------------
preflight() {
    container_runtime_require || die "sin runtime de contenedores"
    command -v openssl > /dev/null 2>&1 || die "falta openssl"
    command -v curl > /dev/null 2>&1 || die "falta curl"
    pf_version="$(ctr --version)"
    say "Runtime: $pf_version"
    pf_major="$(printf '%s' "$pf_version" | sed -n 's/^[^0-9]*\([0-9]\{1,\}\)\..*/\1/p')"
    [ -n "$pf_major" ] && [ "$pf_major" -ge "${HUMO_PODMAN_MIN_MAJOR:-4}" ] || die "Podman «$pf_version» es anterior a la versión mínima ${HUMO_PODMAN_MIN_MAJOR:-4}"
    pf_backend="$(ctr info --format '{{.Host.NetworkBackend}}' 2> /dev/null || true)"
    [ "$pf_backend" = netavark ] || die "red de Podman «$pf_backend»: la resolución por nombre entre contenedores exige netavark y aardvark-dns"
    [ -n "${HUMO_IMAGE_API:-}" ] && [ -n "${HUMO_IMAGE_WEB:-}" ] || die "faltan HUMO_IMAGE_API y HUMO_IMAGE_WEB"
    ctr image exists "$HUMO_IMAGE_API" || die "no existe la imagen $HUMO_IMAGE_API (constrúyela con --target prod)"
    ctr image exists "$HUMO_IMAGE_WEB" || die "no existe la imagen $HUMO_IMAGE_WEB (constrúyela con --target prod)"
}

# El fichero de entorno del humo sale de la PLANTILLA: una variable nueva en la plantilla sin valor de humo lo rompe.
make_env_file() {
    me_template="$quadlet_dir/entorno/aplicacion.env.example"
    : > "$HUMO_ENV_FILE"
    for me_key in $(sed -n 's/^\([A-Z][A-Z0-9_]*\)=.*/\1/p' "$me_template"); do
        case "$me_key" in
            APP_ENV) me_value=staging ;;
            APP_URL) me_value='http://horarios-smoke.example.com' ;;
            APP_NAME) me_value='Gestor de Horarios humo' ;;
            *) die "la plantilla de entorno tiene la variable $me_key sin valor de humo: el humo divergiría de la plantilla" ;;
        esac
        printf '%s=%s\n' "$me_key" "$me_value" >> "$HUMO_ENV_FILE"
    done
    if grep -Eq '^(DB_(OWNER|PLATFORM|RESOLVER)_|DB_URL|PG|POSTGRES_)' "$HUMO_ENV_FILE"; then
        die "el fichero de entorno del humo no puede traer credenciales de rol ni variables de cliente de PostgreSQL"
    fi
}

make_secrets() {
    ms_app_key="$(gen_app_key)"
    owner_pw="$(gen_hex)"
    app_pw="$(gen_hex)"
    platform_pw="$(gen_hex)"
    resolver_pw="$(gen_hex)"
    superuser_pw="$(gen_hex)"
    redis_pw="$(gen_hex)"
    make_secret app-key "$ms_app_key"
    make_secret db-owner "$owner_pw"
    make_secret db-app "$app_pw"
    make_secret db-platform "$platform_pw"
    make_secret db-resolver "$resolver_pw"
    make_secret db-superusuario "$superuser_pw"
    make_secret redis "$redis_pw"
    if [ -n "${HUMO_GHCR_TOKEN:-}" ]; then
        mask_value "$HUMO_GHCR_TOKEN"
    fi
}

# Certificado del servidor de PostgreSQL (la unidad exige ssl=on y sslmode=require): autofirmado, sintético, en el volumen que la unidad monta.
make_tls_volume() {
    mt_dir="$HUMO_WORK/tls"
    mkdir -p "$mt_dir"
    openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=horarios-postgres' \
        -keyout "$mt_dir/server.key" -out "$mt_dir/server.crt" > /dev/null 2>&1
    mt_image="$(unit_value Image "$(unit_file postgres)")"
    ctr volume create "$TLS_VOLUME" > /dev/null
    ctr run --rm --name horarios-smoke-tls-init --user 0 \
        --volume "$mt_dir:/origen:ro,Z" --volume "$TLS_VOLUME:/destino:Z" "$mt_image" \
        sh -c 'install -o postgres -g postgres -m 0600 /origen/server.key /destino/server.key && install -o postgres -g postgres -m 0644 /origen/server.crt /destino/server.crt'
}

# Organización sintética (la semilla de tests/ no va en la imagen prod): como horarios_owner, que por FORCE solo escribe la fila de su contexto.
seed_organization() {
    ctr exec -i "$PG" psql -U horarios -d horarios -v ON_ERROR_STOP=1 -q << SQL
BEGIN;
SET LOCAL ROLE horarios_owner;
SELECT set_config('app.organization_id', '$ORG_ID', true);
INSERT INTO organizations (id, public_id, name) VALUES ($ORG_ID, '$ORG_PUBLIC_ID', 'Organizacion Ficticia Humo');
COMMIT;
SQL
}

# ---------------------------------------------------------------------------------------------------------------------------------
# Fases
# ---------------------------------------------------------------------------------------------------------------------------------
fase_base_de_datos() {
    say "PostgreSQL (infra/postgres/init-roles.sh) y Redis"
    start_unit postgres
    wait_postgres_tcp 240
    wait_healthy "$PG" 60
    start_unit redis
    wait_healthy "$(unit_container_name redis)" 60
    fd_roles="$(sql "select count(*) from pg_roles where rolname in ('horarios_owner','horarios_app','horarios_platform','horarios_resolver')")"
    [ "$fd_roles" = 4 ] || die "init-roles.sh no creó los cuatro roles (hay $fd_roles)"
    fd_tests="$(sql "select count(*) from pg_database where datname = 'horarios_test'")"
    [ "$fd_tests" = 0 ] || die "la base de despliegue incluye horarios_test (REQ-CORE-950)"
    fd_log="$(sql 'show log_statement')"
    [ "$fd_log" = none ] || die "log_statement es «$fd_log», esperado none (REQ-CORE-950)"
}

fase_migraciones() {
    say "Migraciones (owner) y roles-sync, dos veces (idempotencia, REQ-CORE-948)"
    run_oneshot migrate || die "la unidad de migraciones falló"
    fm_count="$(sql 'select count(*) from migrations')"
    [ "$fm_count" -gt 0 ] || die "la unidad de migraciones no migró nada"
    run_oneshot migrate || die "repetir la unidad de migraciones falló"
    [ "$(sql 'select count(*) from migrations')" = "$fm_count" ] || die "repetir las migraciones cambió el esquema (no es idempotente)"
    run_oneshot roles-sync || die "roles-sync falló"
    run_oneshot roles-sync || die "repetir roles-sync falló"
}

fase_version_postgres() {
    say "Versión de PostgreSQL (D-43, REQ-CORE-933)"
    fv_num="$(sql 'show server_version_num')"
    printf 'server_version_num=%s\n' "$fv_num"
    [ "$fv_num" -ge 190000 ] || die "PostgreSQL inferior a 19.0 (D-43)"
    fv_status=0
    run_oneshot migrate --env APP_ENV=production || fv_status=$?
    if [ "$fv_num" -lt 190001 ]; then
        [ "$fv_status" -ne 0 ] || die "migrate con APP_ENV=production sobre PostgreSQL < 19.1 debía fallar (REQ-CORE-933)"
        printf '%s' "$ONESHOT_OUT" | grep -q 'postgres_version_too_low' || die "migrate falló, pero no por la versión de PostgreSQL (falta deployment.postgres_version_too_low)"
    else
        [ "$fv_status" -eq 0 ] || die "migrate con APP_ENV=production sobre PostgreSQL >= 19.1 falló"
    fi
}

fase_organizacion() {
    say "Organización sintética y aislamiento (INV-001)"
    seed_organization
    fo_sin="$(ctr exec "$PG" psql -U horarios_app -d horarios -tAq -c 'select count(*) from organizations')"
    [ "$fo_sin" = 0 ] || die "horarios_app, sin contexto de organización, ve $fo_sin organizaciones (RLS)"
    fo_con="$(ctr exec "$PG" psql -U horarios_app -d horarios -tAq -c "select set_config('app.organization_id','$ORG_ID',true); select count(*) from organizations" | tail -n 1)"
    [ "$fo_con" = 1 ] || die "horarios_app, con contexto, ve $fo_con organizaciones (esperado 1)"
}

fase_servicios() {
    say "Servicios: api, worker, planificador, web y punto de entrada"
    start_unit web
    start_unit api
    start_unit worker
    start_unit scheduler
    start_unit entrada -p "127.0.0.1:$HUMO_PORT:8080"
    for fs_name in "$WEB" "$API" "$WORKER" "$SCHEDULER" "$ENTRADA"; do
        wait_healthy "$fs_name" 180 || die "$fs_name no llegó a estar sano"
    done
    wait_http "$(entry_url)/api/health" 120 || die "el punto de entrada no sirve /api/health"
}

fase_secretos_y_capacidades() {
    say "Secretos y capacidades por proceso (REQ-CORE-947, matriz §6.4)"
    assert_env "$API" "APP_KEY DB_PASSWORD REDIS_PASSWORD" "DB_OWNER_PASSWORD DB_PLATFORM_PASSWORD DB_RESOLVER_PASSWORD DB_URL POSTGRES_PASSWORD"
    assert_env "$WORKER" "APP_KEY DB_PASSWORD REDIS_PASSWORD" "DB_OWNER_PASSWORD DB_PLATFORM_PASSWORD DB_RESOLVER_PASSWORD DB_URL POSTGRES_PASSWORD"
    assert_env "$SCHEDULER" "APP_KEY DB_PASSWORD DB_PLATFORM_PASSWORD REDIS_PASSWORD" "DB_OWNER_PASSWORD DB_RESOLVER_PASSWORD DB_URL POSTGRES_PASSWORD"
    assert_caps "$API" 0000000000000400
    assert_caps "$WORKER" 0000000000000000
    assert_caps "$SCHEDULER" 0000000000000000
    assert_caps "$WEB" 0000000000000000
    assert_caps "$ENTRADA" 0000000000000000
    ctr exec "$API" sh -c 'grep -q " /var/www/html/bootstrap/cache tmpfs " /proc/mounts' || die "bootstrap/cache de la API no es un tmpfs (REQ-CORE-934)"
}

fase_reinicio_api() {
    say "Reinicio de la API: la web sigue y la API vuelve sola (contenedores-y-red, prueba 1; REQ-CORE-952)"
    fra_url="$(entry_url)"
    [ "$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "$fra_url/")" = 200 ] || die "la web no sirve antes del reinicio"
    (
        recreate_unit api
        wait_healthy "$API" 180
    ) &
    fra_pid=$!
    fra_polls=0
    while kill -0 "$fra_pid" 2> /dev/null; do
        fra_code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "$fra_url/" || true)"
        if [ "$fra_code" != 200 ]; then
            wait "$fra_pid" || true
            die "la web dejó de servir (HTTP $fra_code) mientras se reiniciaba la API"
        fi
        fra_polls=$((fra_polls + 1))
        sleep 1
    done
    wait "$fra_pid" || die "la API no volvió a estar sana tras el reinicio"
    printf 'sondeos de la web durante el reinicio: %s (todos 200)\n' "$fra_polls"
    wait_http "$fra_url/api/health" 120 || die "tras reiniciar la API, el punto de entrada no vuelve a servir /api/health"
}

fase_reinicio_postgres() {
    say "Reinicio de PostgreSQL: la API reconecta sin intervención (contenedores-y-red, prueba 2; REQ-CORE-952)"
    frp_url="$(entry_url)"
    frp_api_id="$(ctr inspect --format '{{.Id}} {{.State.StartedAt}}' "$API")"
    recreate_unit postgres
    wait_postgres_tcp 240
    wait_healthy "$PG" 60
    wait_http "$frp_url/api/health" 180 || die "tras reiniciar PostgreSQL, la API no reconecta sola"
    [ "$(ctr inspect --format '{{.Id}} {{.State.StartedAt}}' "$API")" = "$frp_api_id" ] || die "la API se reinició durante la prueba: no fue reconexión sin intervención"
    # El worker y el planificador mantienen la conexión abierta: tras reiniciar PostgreSQL se reinician a propósito (RUNBOOK; skill colas-y-workers).
    recreate_unit worker
    recreate_unit scheduler
    wait_healthy "$WORKER" 180
    wait_healthy "$SCHEDULER" 180
}

# La API (o el worker) con una configuración insegura NO arranca (REQ-CORE-931 y 932): el contenedor termina con código distinto de cero.
guard_must_fail() {
    gf_label="$1"
    gf_unit="$2"
    shift 2
    gf_name="$(unit_container_name "$gf_unit")-sabotaje"
    UNIT_NAME_SUFFIX=-sabotaje
    start_unit "$gf_unit" "$@"
    UNIT_NAME_SUFFIX=''
    gf_i=0
    gf_state=running
    while [ "$gf_i" -lt 90 ]; do
        gf_state="$(ctr inspect --format '{{.State.Status}}' "$gf_name")"
        case "$gf_state" in exited | stopped) break ;; esac
        sleep 2
        gf_i=$((gf_i + 2))
    done
    case "$gf_state" in
        exited | stopped) ;;
        *)
            smoke_destroy_container "$gf_name"
            die "guarda «$gf_label»: el contenedor siguió en marcha con una configuración insegura (REQ-CORE-931/932)"
            ;;
    esac
    gf_code="$(ctr inspect --format '{{.State.ExitCode}}' "$gf_name")"
    if [ "$gf_code" = 0 ]; then
        smoke_destroy_container "$gf_name"
        die "guarda «$gf_label»: el contenedor terminó con código 0, esperado distinto de cero"
    fi
    printf 'guarda «%s»: no arranca (código %s); registro del contenedor:\n' "$gf_label" "$gf_code"
    ctr logs --tail 3 "$gf_name" 2>&1 | sed 's/^/    /' || true
    smoke_destroy_container "$gf_name"
}

fase_guardas() {
    say "Guardas de entorno: la API no arranca con configuración insegura (REQ-CORE-931, 932)"
    guard_must_fail "secreto de más: DB_OWNER_PASSWORD en la API" api --secret horarios-smoke-db-owner,type=env,target=DB_OWNER_PASSWORD
    guard_must_fail "secreto de más: DB_PLATFORM_PASSWORD en el worker" worker --secret horarios-smoke-db-platform,type=env,target=DB_PLATFORM_PASSWORD
    guard_must_fail "APP_DEBUG=true" api --env APP_DEBUG=true
    guard_must_fail "DB_CONNECTION vacío" api --env DB_CONNECTION=
    guard_must_fail "DB_SSLMODE=prefer" api --env DB_SSLMODE=prefer
    guard_must_fail "CACHE_STORE=database" api --env CACHE_STORE=database
    # La API real sigue sirviendo mientras tanto.
    wait_http "$(entry_url)/api/health" 30 || die "la API dejó de servir durante las pruebas de guarda"
}

# Contraseña de horarios_app (REQ-CORE-954): nuevo secreto -> init-roles.sh -> reiniciar SOLO api, worker y planificador -> salud y la antigua ya no autentica.
fase_rotacion() {
    say "Rotación de la contraseña de horarios_app (REQ-CORE-954, spec §6.5)"
    fr_old="$app_pw"
    fr_new="$(gen_hex)"
    mask_value "$fr_new"
    fr_untouched="$PG $(unit_container_name redis) $WEB $ENTRADA"
    fr_before=''
    for fr_c in $fr_untouched; do
        fr_before="$fr_before$(ctr inspect --format '{{.Id}} {{.State.StartedAt}}' "$fr_c");"
    done
    # 1. Reafirmar los roles con el valor nuevo (idempotente). Las cuatro contraseñas por entrada estándar: ninguna en la línea de órdenes.
    printf '%s\n%s\n%s\n%s\n' "$owner_pw" "$fr_new" "$platform_pw" "$resolver_pw" | ctr exec -i \
        --env PGUSER=horarios --env POSTGRES_DB=horarios --env HORARIOS_DATABASES=horarios "$PG" sh -c \
        'IFS= read -r HORARIOS_OWNER_PASSWORD; IFS= read -r HORARIOS_APP_PASSWORD; IFS= read -r HORARIOS_PLATFORM_PASSWORD; IFS= read -r HORARIOS_RESOLVER_PASSWORD; export HORARIOS_OWNER_PASSWORD HORARIOS_APP_PASSWORD HORARIOS_PLATFORM_PASSWORD HORARIOS_RESOLVER_PASSWORD; exec bash /docker-entrypoint-initdb.d/10-roles.sh' \
        || die "init-roles.sh no se pudo reaplicar con la contraseña nueva"
    # 2. Secreto nuevo y reinicio de SOLO las unidades que lo reciben (matriz §6.4: api, worker, planificador).
    smoke_destroy_container "$API" "$WORKER" "$SCHEDULER"
    make_secret db-app "$fr_new"
    app_pw="$fr_new"
    start_unit api
    start_unit worker
    start_unit scheduler
    for fr_c in "$API" "$WORKER" "$SCHEDULER"; do
        wait_healthy "$fr_c" 180 || die "$fr_c no está sano con la contraseña nueva"
    done
    wait_http "$(entry_url)/api/health" 120 || die "tras la rotación, /api/health no responde"
    # 3. Lo demás no se tocó.
    fr_after=''
    for fr_c in $fr_untouched; do
        fr_after="$fr_after$(ctr inspect --format '{{.Id}} {{.State.StartedAt}}' "$fr_c");"
    done
    [ "$fr_before" = "$fr_after" ] || die "la rotación reinició unidades que no la reciben (postgres, redis, web o entrada)"
    # 4. La antigua ya no autentica y la nueva sí. Por el nombre de red (la conexión local por 127.0.0.1 es «trust» en la imagen: no probaría nada).
    fr_probe_old="$(printf '%s\n' "$fr_old" | ctr exec -i "$PG" sh -c 'IFS= read -r PGPASSWORD; export PGPASSWORD; psql -h horarios-postgres -U horarios_app -d horarios -tAq -c "select 1" 2>&1' || true)"
    printf '%s' "$fr_probe_old" | grep -q 'password authentication failed' || die "la contraseña antigua de horarios_app no fue rechazada por autenticación (salida sin valores omitida)"
    fr_probe_new="$(printf '%s\n' "$fr_new" | ctr exec -i "$PG" sh -c 'IFS= read -r PGPASSWORD; export PGPASSWORD; psql -h horarios-postgres -U horarios_app -d horarios -tAq -c "select 1" 2>&1' || true)"
    [ "$fr_probe_new" = 1 ] || die "la contraseña nueva de horarios_app no autentica"
    printf 'rotación verificada: antigua rechazada, nueva aceptada, api, worker y planificador reiniciados; postgres, redis, web y entrada intactos\n'
}

# Reversión (REQ-CORE-953, DEC-174): el esquema ya está migrado por la versión del PR; arranca la imagen API publicada ANTERIOR.
fase_reversion() {
    say "Reversión: la imagen API anterior sobre el esquema migrado por esta versión (REQ-CORE-953)"
    frv_owner="$(printf '%s' "${GITHUB_REPOSITORY_OWNER:-}" | tr 'A-Z' 'a-z')"
    frv_prefix="${HUMO_PREFIJO_IMAGEN:-ghcr.io/$frv_owner/gestor-horarios}"
    frv_previous=''
    if [ -n "${HUMO_GHCR_TOKEN:-}" ] && [ -n "${HUMO_COMMIT_BASE:-}" ] && { [ -n "$frv_owner" ] || [ -n "${HUMO_PREFIJO_IMAGEN:-}" ]; }; then
        printf '%s' "$HUMO_GHCR_TOKEN" | ctr login ghcr.io --username "${HUMO_GHCR_USUARIO:-github}" --password-stdin > /dev/null
        for frv_commit in $(git -C "$repo" rev-list --first-parent -n "${HUMO_PREVIAS_MAX:-15}" "$HUMO_COMMIT_BASE" 2> /dev/null); do
            if ctr pull --quiet "$frv_prefix-api:sha-$frv_commit" > /dev/null 2>&1; then
                frv_previous="$frv_prefix-api:sha-$frv_commit"
                printf 'imagen previa encontrada: sha-%s\n' "$frv_commit"
                break
            fi
        done
        ctr logout ghcr.io > /dev/null 2>&1 || true
    fi
    if [ -z "$frv_previous" ]; then
        if [ "${HUMO_PRIMERA_VERSION:-}" = 1 ]; then
            REVERSION='SIN VERIFICAR (primer arranque explícito, HUMO_PRIMERA_VERSION=1)'
            printf 'REVERSIÓN SIN VERIFICAR (REQ-CORE-953): no hay imagen API previa publicada para develop y HUMO_PRIMERA_VERSION=1 lo admite de forma explícita.\n'
            return 0
        fi
        die "REQ-CORE-953: no hay imagen API previa publicada en GHCR (sha-<commit previo> de develop) o no se puede leer. La reversión no se ha probado y el humo falla en cerrado. Primer arranque: fija HUMO_PRIMERA_VERSION=1 de forma explícita."
    fi
    smoke_destroy_container "$API"
    HUMO_IMAGE_API="$frv_previous"
    start_unit api
    wait_healthy "$API" 180 || die "la imagen API anterior no arranca sobre el esquema migrado por esta versión (expand/contract roto, REQ-CORE-953)"
    wait_http "$(entry_url)/api/health" 120 || die "la imagen API anterior no responde /api/health sobre el esquema nuevo (REQ-CORE-953)"
    REVERSION='VERIFICADA'
}

smoke_run_inner() {
    preflight
    trap 'smoke_exit_trap $?' EXIT
    smoke_cleanup
    HUMO_ENV_FILE="$HUMO_WORK/aplicacion.env"
    make_env_file
    say "Red por nombre y secretos sintéticos"
    ctr network create "$NET" > /dev/null
    make_secrets
    make_tls_volume
    fase_base_de_datos
    fase_migraciones
    fase_version_postgres
    fase_organizacion
    fase_servicios
    fase_secretos_y_capacidades
    run_playwright base
    fase_reinicio_api
    run_playwright "tras reiniciar la API"
    fase_reinicio_postgres
    run_playwright "tras reiniciar PostgreSQL"
    fase_guardas
    fase_rotacion
    run_playwright "tras rotar la contraseña"
    fase_reversion
    if [ "$REVERSION" = VERIFICADA ]; then
        run_playwright "tras la reversión"
    fi
    say "Humo de despliegue completo. Reversión: $REVERSION."
}

smoke_exit_trap() {
    set_status="$1"
    trap - EXIT
    if [ "$set_status" != 0 ]; then
        echo "humo-despliegue: FALLÓ; estado de los contenedores:" >&2
        ctr ps --all --filter name=horarios-smoke- --format '{{.Names}} {{.Status}}' >&2 2> /dev/null || true
    fi
    smoke_cleanup
    exit "$set_status"
}

# Contenedor externo: crea el directorio de trabajo, ejecuta el humo vigilando su salida y comprueba al final que ningún valor de
# secreto aparece en ella (REQ-CORE-954).
smoke_run() {
    sr_work="$(mktemp -d)"
    HUMO_WORK="$sr_work"
    export HUMO_WORK
    : > "$sr_work/patrones"
    exec 3>&1
    sr_log="$sr_work/humo.log"
    {
        sr_status=0
        sh "$self" inner || sr_status=$?
        echo "$sr_status" > "$sr_work/estado"
    } 2>&1 | tee "$sr_log"
    sr_status="$(cat "$sr_work/estado" 2> /dev/null || echo 1)"
    sr_leak=0
    if [ ! -s "$sr_work/patrones" ] && [ "$sr_status" != 0 ]; then
        # Falló antes de crear ningún secreto (comprobaciones previas): no hay valores que vigilar.
        sr_leak=0
        echo "Comprobación del registro: omitida (el humo falló antes de crear secretos)."
    else
        verify_log_clean "$sr_work/patrones" "$sr_log" || sr_leak=$?
    fi
    case "$sr_leak" in
        0) [ -s "$sr_work/patrones" ] && echo "Comprobación del registro: ningún valor de secreto aparece en la salida del humo." ;;
        1) echo "humo-despliegue: FUGA: un valor de secreto aparece en el registro del humo (REQ-CORE-954)." >&2; sr_status=1 ;;
        *) echo "humo-despliegue: no se pudo comprobar el registro." >&2; sr_status=1 ;;
    esac
    rm -rf "$sr_work"
    exit "$sr_status"
}

main() {
    case "${1:-run}" in
        run) smoke_run ;;
        inner)
            [ -n "${HUMO_WORK:-}" ] || die "inner se lanza desde «run»"
            smoke_run_inner
            ;;
        limpiar)
            container_runtime_require || die "sin runtime de contenedores"
            smoke_cleanup
            ;;
        args)
            shift
            [ "$#" -ge 1 ] || die "uso: args <unidad.container> [opciones…]"
            unit_args "$@"
            ;;
        *) die "uso: humo-despliegue.sh [run|limpiar|args <unidad>]" ;;
    esac
}

if [ -z "${HUMO_SOURCE_ONLY:-}" ]; then
    main "$@"
fi
