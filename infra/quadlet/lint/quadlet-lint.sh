#!/bin/sh
# quadlet-lint: reglas de contenido de las unidades Quadlet y del generador (spec 0.12 §6.3 Q1 a Q10, §6.4, §6.8 y §9;
# REQ-CORE-945 a 951; DEC-172; OPEN-12-10 A). POSIX puro, sin dependencias; control positivo por regla.
#
# Uso:
#   quadlet-lint.sh check [--release] [directorio]   reglas Q1 a Q9 y las de la spec sobre infra/quadlet (o el directorio dado).
#                                                    --release rechaza el marcador de digest y <propietario> (lo usa el despliegue).
#   quadlet-lint.sh control                          CONTROL POSITIVO: una copia limpia pasa y cada sabotaje (uno por regla) la
#                                                    pone en rojo con el identificador de su regla. Sin Podman.
#   quadlet-lint.sh generate [directorio]            Q10: el generador de Quadlet acepta todas las unidades (modo de prueba).
#                                                    Variable QUADLET_GENERATOR: ruta del generador (solo para el control o un
#                                                    Podman instalado en otro sitio). QUADLET_MIN_PODMAN_MAJOR (por omisión 5).
#   quadlet-lint.sh generator-control                el generador RECHAZA una clave desconocida (solo en CI, necesita Podman).
#
# Salida: 0 si todo cumple; 1 si alguna regla falla (cada fallo, en stderr, con su identificador entre corchetes); 2 si el uso es
# incorrecto. Reglas: Q1 dependencias, Q2 direcciones IP, Q3 red por nombre, Q4 chequeo de salud, Q5 SELinux/privilegios/sockets,
# Q6 imágenes por digest, Q7 secretos exactos por unidad, Q8 sin valores secretos, Q9 sin «compose down», Q10 generador;
# INV inventario, H1 endurecimiento (OPEN-12-15 A), S1 valores fijos de seguridad, P1 PostgreSQL y Redis (REQ-CORE-950),
# C1 cachés no persistentes (REQ-CORE-934), T1 Traefik sin socket, W1 la web no conoce la API (DEC-175).
set -eu
LC_ALL=C
export LC_ALL

here="$(cd "$(dirname "$0")" && pwd)"
default_dir="$(cd "$here/.." && pwd)"
failures=0

err() {
    rule="$1"
    shift
    printf 'quadlet-lint: [%s] %s\n' "$rule" "$*" >&2
    failures=$((failures + 1))
}

# Líneas útiles: sin comentarios de línea completa ni líneas en blanco.
body() {
    grep -vE '^[[:space:]]*(#|$)' "$1" || true
}

zero_digest=0000000000000000000000000000000000000000000000000000000000000000

# --- Datos de la spec -------------------------------------------------------------------------------------------------------

# Unidades .container esperadas (REQ-CORE-945; OPEN-12-02, 03, 04 y 11 con su opción A).
units="horarios-postgres horarios-redis horarios-api horarios-worker horarios-scheduler horarios-web horarios-migrate horarios-roles-sync horarios-entrada"
# Ficheros que acompañan a las unidades (relativos al directorio).
companions="horarios-consola.sh entorno/aplicacion.env.example traefik/traefik.yml traefik/dinamico.yml redis/horarios-redis.sh"

# Matriz de secretos de §6.4 (Q7): exactamente estos, ni uno más.
secrets_of() {
    case "$1" in
        horarios-api | horarios-worker) echo "horarios-app-key horarios-db-app horarios-redis" ;;
        horarios-scheduler) echo "horarios-app-key horarios-db-app horarios-db-platform horarios-redis" ;;
        horarios-web | horarios-entrada) echo "" ;;
        horarios-migrate) echo "horarios-app-key horarios-db-owner" ;;
        horarios-roles-sync) echo "horarios-app-key horarios-db-owner horarios-db-platform" ;;
        horarios-postgres) echo "horarios-db-app horarios-db-owner horarios-db-platform horarios-db-resolver horarios-db-superusuario" ;;
        horarios-redis) echo "horarios-redis" ;;
        horarios-consola) echo "horarios-app-key horarios-db-platform horarios-db-resolver" ;;
        *) return 1 ;;
    esac
}

# Variable de entorno por la que cada secreto llega al proceso (OPEN-12-05 A). En PostgreSQL la leen solo los scripts de inicio.
target_of() {
    case "$1:$2" in
        horarios-postgres:horarios-db-owner) echo HORARIOS_OWNER_PASSWORD ;;
        horarios-postgres:horarios-db-app) echo HORARIOS_APP_PASSWORD ;;
        horarios-postgres:horarios-db-platform) echo HORARIOS_PLATFORM_PASSWORD ;;
        horarios-postgres:horarios-db-resolver) echo HORARIOS_RESOLVER_PASSWORD ;;
        horarios-postgres:horarios-db-superusuario) echo POSTGRES_PASSWORD ;;
        horarios-redis:horarios-redis) echo "" ;; # se monta como fichero (type=mount): no pasa por el entorno
        *:horarios-app-key) echo APP_KEY ;;
        *:horarios-db-app) echo DB_PASSWORD ;;
        *:horarios-db-owner) echo DB_OWNER_PASSWORD ;;
        *:horarios-db-platform) echo DB_PLATFORM_PASSWORD ;;
        *:horarios-db-resolver) echo DB_RESOLVER_PASSWORD ;;
        *:horarios-redis) echo REDIS_PASSWORD ;;
        *) echo "?" ;;
    esac
}

deps_of() {
    case "$1" in
        horarios-api | horarios-worker | horarios-scheduler) echo "horarios-postgres horarios-redis" ;;
        horarios-migrate | horarios-roles-sync) echo "horarios-postgres" ;;
        horarios-entrada) echo "horarios-api horarios-web" ;;
        *) echo "" ;;
    esac
}

# Procesos de la API (misma imagen, entrypoint de despliegue): llevan los valores fijos de seguridad y las cachés no persistentes.
is_app_unit() {
    case "$1" in
        horarios-api | horarios-worker | horarios-scheduler | horarios-migrate | horarios-roles-sync | horarios-consola) return 0 ;;
        *) return 1 ;;
    esac
}

# Usuario del proceso (User=) por unidad; vacío = el de la imagen.
user_of() {
    case "$1" in
        horarios-redis) echo redis ;;
        horarios-entrada) echo "65532:65532" ;;
        *) echo "" ;;
    esac
}

# Exec= fijo de las unidades cuya orden no cambia; vacío = no se comprueba aquí (PostgreSQL lo comprueba P1; migrate y roles-sync, REQ-CORE-948).
exec_of() {
    case "$1" in
        horarios-worker) echo "php artisan queue:work --tries=3 --max-time=3600" ;;
        horarios-scheduler) echo "php artisan schedule:work" ;;
        horarios-redis) echo "sh /usr/local/bin/horarios-redis.sh serve" ;;
        *) echo "" ;;
    esac
}

has_health_notify() {
    case "$1" in
        horarios-api | horarios-web | horarios-postgres | horarios-redis | horarios-entrada) return 0 ;;
        *) return 1 ;;
    esac
}

allowed_caps() {
    case "$1" in
        horarios-api) echo "NET_BIND_SERVICE" ;;
        horarios-postgres) echo "CHOWN DAC_OVERRIDE FOWNER SETGID SETUID" ;;
        *) echo "" ;;
    esac
}

# --- Ayudas de lectura --------------------------------------------------------------------------------------------------------

# Opciones de «podman run» de la consola, normalizadas a «opción<TAB>valor» (una por línea). Parseo tolerante: admite «--opt valor» y
# «--opt=valor», varias opciones por línea y continuaciones con «\». Lo que no está en la LISTA BLANCA de las opciones que usa el guion
# sale como «BAD<TAB>token»; el tramo posterior a la imagen sale como «TAIL<TAB>…» (debe ser «php artisan "$command" "$@"»).
console_opts() {
    body "$1" | sed -e ':a' -e '/\\$/N; s/\\\n[[:space:]]*/ /; ta' | grep -E '(^|[[:space:]])podman[[:space:]]+run([[:space:]]|$)' \
        | sed 's/.*podman[[:space:]]\{1,\}run[[:space:]]*//' | awk '
        function strip(s) { gsub(/^"|"$/, "", s); return s }
        {
            i = 1
            while (i <= NF) {
                t = $i
                if (t == "--rm" || t == "$terminal") { i++; continue }
                if (t ~ /^(--network|--security-opt|--cap-drop|--tmpfs|--env-file|--secret|--env)(=|$)/ || t == "-e") {
                    opt = t
                    if (index(t, "=") > 0) { opt = substr(t, 1, index(t, "=") - 1); val = substr(t, index(t, "=") + 1); i++ }
                    else { val = $(i + 1); i += 2 }
                    print opt "\t" strip(val)
                    continue
                }
                if (strip(t) == "$image") {
                    rest = ""
                    for (j = i + 1; j <= NF; j++) rest = rest (j > i + 1 ? " " : "") $j
                    print "TAIL\t" rest
                    break
                }
                print "BAD\t" t
                i++
            }
        }'
}

# Pares NOMBRE=valor del entorno de una unidad (Environment=, varios por línea) o de la consola (-e/--env), uno por línea.
env_tokens() {
    case "$1" in
        *.sh) console_opts "$1" | awk -F'\t' '$1 == "-e" || $1 == "--env" {print $2}' ;;
        *) key_vals "$1" Environment | tr -s ' \t' '\n\n' ;;
    esac
}

# Primera aparición del valor (M3: Podman usa la ÚLTIMA; por eso S1 exige además una sola aparición, ver env_count).
env_val() {
    env_tokens "$1" | sed -n "s/^$2=//p" | head -n 1
}

env_count() {
    env_tokens "$1" | grep -c "^$2=" || true
}

# Valores de una clave de unidad, uno por línea (tolera espacios alrededor del «=», como systemd).
key_vals() {
    body "$1" | sed -n "s/^[[:space:]]*$2[[:space:]]*=[[:space:]]*//p"
}

# Último valor de un ajuste de PostgreSQL en la línea Exec= («-c nombre=valor» o «--nombre=valor»); vacío si no se fija.
pg_last() {
    key_vals "$1" Exec | tr -s ' \t' '\n\n' | awk -v name="$2" '
        { s = ""
          if (prev == "-c") s = $0
          else if ($0 ~ /^--/) s = substr($0, 3)
          prev = $0
          n = index(s, "=")
          if (n > 0 && tolower(substr(s, 1, n - 1)) == name) v = substr(s, n + 1) }
        END { print v }'
}

# ¿Hay una IP literal (IPv4 o IPv6) en las líneas útiles? (Q2)
has_ip() {
    # Excepción acotada: el bucle local 127.0.0.1 en un HealthCmd (la sonda corre dentro del propio contenedor; nginx escucha solo
    # en IPv4 y «localhost» puede resolver antes a ::1). En cualquier otra clave sigue siendo una IP literal.
    body "$1" | sed '/^HealthCmd=/s/127\.0\.0\.1/loopback/g' | grep -Eq '(^|[^0-9A-Za-z.])[0-9]{1,3}(\.[0-9]{1,3}){3}([^0-9A-Za-z]|$)' && return 0
    body "$1" | sed '/^HealthCmd=/s/127\.0\.0\.1/loopback/g' | grep -Eq '(^|[^0-9A-Za-z:])([0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4}([^0-9A-Za-z:]|$)' && return 0
    return 1
}

is_marker() {
    printf '%s' "$1" | grep -Eq '^<[^<>]+>$'
}

# --- Reglas por fichero ---------------------------------------------------------------------------------------------------------

check_common_file() {
    file="$1"
    label="$2"
    # Q2: ninguna IP literal. Q8: ningún material secreto. Q9: nunca «compose down».
    if has_ip "$file"; then err Q2 "$label: contiene una dirección IP literal (las referencias entre servicios son por nombre)."; fi
    if body "$file" | grep -Eq 'base64:[A-Za-z0-9+/=]{8,}|-----BEGIN [A-Z ]*PRIVATE KEY'; then err Q8 "$label: contiene material que parece un secreto (clave o PEM)."; fi
    if body "$file" | grep -Eq 'compose[[:space:]]+down'; then err Q9 "$label: usa «compose down» (destruye la red y rompe la resolución)."; fi
}

check_unit() {
    file="$1"
    unit="$2"
    label="$unit.container"

    if ! secrets_of "$unit" > /dev/null; then
        err Q7 "$label: unidad fuera de la matriz de §6.4 (una unidad nueva exige cambiar la spec o ADR-005)."
        return 0
    fi
    check_common_file "$file" "$label"

    # Q1 · dependencias solo con Wants= y After=.
    if body "$file" | grep -Eq '^(Requires|BindsTo|Requisite|PartOf|Upholds|Conflicts)='; then
        err Q1 "$label: usa Requires=, BindsTo=, Requisite=, PartOf=, Upholds= o Conflicts= (arrastran paradas y reinicios; solo Wants= y After=)."
    fi
    for dep in $(deps_of "$unit"); do
        for key in Wants After; do
            if ! key_vals "$file" "$key" | grep -Fq "$dep.service"; then err Q1 "$label: falta $key=$dep.service."; fi
        done
    done

    # W1 · la web no conoce la API (DEC-175).
    if [ "$unit" = horarios-web ] && body "$file" | grep -Eq 'horarios-api|horarios-entrada'; then
        err W1 "$label: la web no debe conocer la API ni el punto de entrada (DEC-175)."
    fi

    # Q3 · red por nombre.
    networks="$(key_vals "$file" Network)"
    if [ "$networks" != horarios-net ]; then err Q3 "$label: Network= debe ser exactamente «horarios-net» (por nombre, nunca una unidad .network)."; fi

    # Q4 · chequeo de salud en todo servicio de larga vida.
    oneshot=0
    if key_vals "$file" Type | grep -Fxq oneshot; then oneshot=1; fi
    if [ "$oneshot" = 0 ]; then
        if ! key_vals "$file" HealthCmd | grep -q .; then err Q4 "$label: servicio de larga vida sin HealthCmd=."; fi
        if has_health_notify "$unit" && ! key_vals "$file" Notify | grep -Fxq healthy; then err Q4 "$label: falta Notify=healthy."; fi
    elif key_vals "$file" Restart | grep -q .; then
        err Q4 "$label: una unidad de un solo uso no lleva Restart=."
    fi

    # Q5 · SELinux, privilegios y sockets.
    volumes="$(key_vals "$file" Volume)"
    old_ifs="$IFS"
    IFS='
'
    for volume in $volumes; do
        opts="$(printf '%s' "$volume" | awk -F: '{print $3}')"
        case ",$opts," in
            *,Z, | *,z,) ;;
            *) err Q5 "$label: Volume=$volume sin :Z (o :z justificado) para SELinux." ;;
        esac
        # Lista blanca de orígenes (M1): solo un volumen con nombre «horarios-*» o una ruta relativa «./…» (junto a las unidades).
        # Cualquier origen que empiece por «/» o «%» (/run, /var/run, %t/podman, /, especificadores de systemd) o suba con «..» se rechaza.
        source="${volume%%:*}"
        case "$source" in
            horarios-*)
                if ! printf '%s' "$source" | grep -Eq '^horarios-[A-Za-z0-9_.-]+$'; then err Q5 "$label: Volume=$volume: nombre de volumen no admitido."; fi
                ;;
            ./*)
                if printf '%s' "$source" | grep -Eq '(^|/)\.\.(/|$)'; then err Q5 "$label: Volume=$volume sube de directorio con «..»."; fi
                ;;
            *) err Q5 "$label: Volume=$volume: origen fuera de la lista blanca (solo volúmenes «horarios-*» y rutas «./…»; nada que empiece por «/» o «%»)." ;;
        esac
        case "$volume" in
            *.sock*) err Q5 "$label: Volume=$volume apunta a un socket (prohibido el socket de Podman)." ;;
        esac
        case "$volume" in
            *.volume:*) err Q3 "$label: Volume=$volume referencia una unidad .volume (se usa el volumen por nombre)." ;;
        esac
        if is_app_unit "$unit"; then
            case "$(printf '%s' "$volume" | awk -F: '{print $2}')" in
                /var/www/html*) err C1 "$label: Volume=$volume hace persistente un directorio de la aplicación (storage y cachés no persisten)." ;;
            esac
        fi
    done
    IFS="$old_ifs"
    if body "$file" | grep -Eq '^[[:space:]]*(Privileged|PodmanArgs|GlobalArgs|SeccompProfile|Sysctl|Unmask|ExecStartPre|SecurityLabelDisable|SecurityLabelType|AddDevice|Mount|Pod|UserNS|PidsLimit)[[:space:]]*=|^[[:space:]]*Network[[:space:]]*=([[:space:]]*host|.*\.network)'; then
        err Q5 "$label: usa una clave que desactiva el aislamiento o la red por nombre (Privileged, PodmanArgs, GlobalArgs, SeccompProfile, Sysctl, Unmask, ExecStartPre, SecurityLabel*, Mount, UserNS, Network=host…)."
    fi
    # User= y Exec=: cada unidad lleva solo los suyos (un usuario o una orden distintos cambian lo que se ejecuta y con qué identidad).
    user_got="$(key_vals "$file" User | tr '\n' ' ' | sed 's/ $//')"
    if [ "$user_got" != "$(user_of "$unit")" ]; then err Q5 "$label: User=«$user_got» distinto del esperado «$(user_of "$unit")» (nunca root ni uno de más)."; fi
    exec_want="$(exec_of "$unit")"
    if [ -n "$exec_want" ]; then
        exec_got="$(key_vals "$file" Exec)"
        if [ "$exec_got" != "$exec_want" ]; then err Q5 "$label: Exec=«$exec_got» distinto del esperado «$exec_want» (una sola línea)."; fi
    fi
    if key_vals "$file" PublishPort | grep -q . && [ "$unit" != horarios-entrada ]; then
        err P1 "$label: PublishPort= solo en el punto de entrada (PostgreSQL, Redis y la API no se publican al host)."
    fi

    # Q6 · imagen por digest, sin actualización automática.
    if key_vals "$file" AutoUpdate | grep -q .; then err Q6 "$label: AutoUpdate= prohibido (el despliegue es por digest, DEC-168)."; fi
    if [ "$(key_vals "$file" Image | wc -l)" -ne 1 ]; then
        err Q6 "$label: debe tener exactamente una línea Image=."
    else
        image="$(key_vals "$file" Image)"
        check_image "$label" "$image"
    fi

    # Q7 · exactamente los secretos de la matriz (nombre y variable de destino).
    actual="$(key_vals "$file" Secret | sed 's/,.*//' | sort -u | tr '\n' ' ' | sed 's/ $//')"
    expected="$(secrets_of "$unit" | tr ' ' '\n' | sort -u | tr '\n' ' ' | sed 's/ $//')"
    if [ "$actual" != "$expected" ]; then err Q7 "$label: secretos [$actual] distintos de la matriz [$expected]."; fi
    old_ifs="$IFS"
    IFS='
'
    for line in $(key_vals "$file" Secret); do
        name="${line%%,*}"
        target="$(printf '%s' "$line" | sed -n 's/.*target=\([^,]*\).*/\1/p')"
        want="$(target_of "$unit" "$name")"
        if [ "$target" != "$want" ]; then err Q7 "$label: el secreto $name debe llegar como «$want» (llega como «$target»)."; fi
        secret_type="$(printf '%s' "$line" | sed -n 's/.*type=\([^,]*\).*/\1/p')"
        if [ -n "$want" ] && [ "$secret_type" != env ]; then err Q7 "$label: el secreto $name debe ser type=env (es «$secret_type»)."; fi
    done
    IFS="$old_ifs"
    check_forbidden_credentials "$file" "$label" "$unit"

    # Q8 · ningún valor de secreto en Environment=.
    for pair in $(env_tokens "$file"); do
        check_env_pair "$label" "$pair"
    done

    # H1 · endurecimiento (OPEN-12-15 A).
    if ! key_vals "$file" NoNewPrivileges | grep -Fxq true; then err H1 "$label: falta NoNewPrivileges=true."; fi
    if ! key_vals "$file" DropCapability | grep -Fxq ALL; then err H1 "$label: falta DropCapability=ALL."; fi
    allowed="$(allowed_caps "$unit")"
    for cap in $(key_vals "$file" AddCapability); do
        case " $allowed " in
            *" $cap "*) ;;
            *) err H1 "$label: AddCapability=$cap no está en la lista imprescindible de la unidad ($allowed)." ;;
        esac
    done

    if is_app_unit "$unit"; then
        check_app_fixed "$file" "$label"
        if ! key_vals "$file" Tmpfs | grep -q '^/var/www/html/bootstrap/cache:'; then
            err C1 "$label: falta Tmpfs=/var/www/html/bootstrap/cache (las cachés de optimize, con valores de entorno, no van a disco ni a la imagen)."
        fi
        # Exactamente un EnvironmentFile (M3): un segundo fichero de entorno podría pisar valores fijos o traer credenciales.
        if [ "$(key_vals "$file" EnvironmentFile)" != entorno/aplicacion.env ]; then err Q8 "$label: debe haber exactamente un EnvironmentFile=entorno/aplicacion.env."; fi
    fi
}

# Q6 sobre una referencia de imagen.
check_image() {
    label="$1"
    image="$2"
    case "$image" in
        *@sha256:*) ;;
        *)
            err Q6 "$label: Image=$image sin digest (etiqueta móvil)."
            return 0
            ;;
    esac
    digest="${image##*@sha256:}"
    if ! printf '%s' "$digest" | grep -Eq '^[0-9a-f]{64}$'; then err Q6 "$label: Image=$image con digest que no es sha256 de 64 hex."; fi
    name="${image%%@*}"
    last="${name##*/}"
    tag=
    case "$last" in *:*) tag="${last#*:}" ;; esac
    case "$tag" in latest | main | master | stable | edge) err Q6 "$label: Image=$image con etiqueta móvil «$tag»." ;; esac
    case "$image" in
        ghcr.io/*) ;;
        *) [ -n "$tag" ] || err Q6 "$label: Image=$image sin etiqueta legible junto al digest (etiqueta@sha256:…)." ;;
    esac
    if [ "$digest" = "$zero_digest" ]; then
        case "$image" in
            ghcr.io/*) [ "$release" = 0 ] || err Q6 "$label: Image=$image lleva el marcador de digest (con --release se exige el digest real)." ;;
            *) err Q6 "$label: Image=$image: el marcador de digest solo vale para las imágenes propias." ;;
        esac
    fi
    case "$image" in
        *'<'*) [ "$release" = 0 ] || err Q6 "$label: Image=$image lleva <propietario> (con --release se exige el nombre real)." ;;
    esac
}

# Q7 · credenciales privilegiadas fuera de la matriz, aunque sea solo el nombre de usuario (REQ-CORE-932).
check_forbidden_credentials() {
    file="$1"
    label="$2"
    unit="$3"
    [ "$unit" = horarios-postgres ] && return 0
    allowed_secrets="$(secrets_of "$unit")"
    for pair in DB_OWNER_:horarios-db-owner DB_PLATFORM_:horarios-db-platform DB_RESOLVER_:horarios-db-resolver; do
        prefix="${pair%%:*}"
        secret="${pair##*:}"
        case " $allowed_secrets " in *" $secret "*) continue ;; esac
        if body "$file" | grep -Eq "$prefix"; then err Q7 "$label: menciona $prefix* sin recibir $secret (ni siquiera el usuario; REQ-CORE-932)."; fi
    done
    if body "$file" | grep -Eq '(^|[^A-Z_])(DB_URL|PGPASSWORD|PGUSER|PGSERVICE|PGPASSFILE|POSTGRES_PASSWORD)'; then
        err Q7 "$label: usa DB_URL o variables de cliente de PostgreSQL (pisan el rol de la conexión; REQ-CORE-932)."
    fi
}

check_env_pair() {
    label="$1"
    pair="$2"
    name="${pair%%=*}"
    value="${pair#*=}"
    [ "$name" = "$pair" ] && return 0
    if printf '%s' "$name" | grep -Eiq 'PASS|SECRET|TOKEN|KEY' && [ -n "$value" ] && ! is_marker "$value"; then
        err Q8 "$label: $name lleva un valor en la unidad (los secretos van como secretos de Podman)."
    fi
}

# S1 · valores fijos de seguridad de los procesos de la API (#28, REQ-CORE-931, REQ-CORE-950, DEC-173).
check_app_fixed() {
    file="$1"
    label="$2"
    for pair in APP_DEBUG:false LOG_CHANNEL:stderr DB_CONNECTION:pgsql DB_DATABASE:horarios DB_USERNAME:horarios_app CACHE_STORE:redis QUEUE_CONNECTION:database; do
        name="${pair%%:*}"
        want="${pair##*:}"
        got="$(env_val "$file" "$name")"
        if [ "$got" != "$want" ]; then err S1 "$label: $name debe fijarse a «$want» (vale «$got»)."; fi
        if [ "$(env_count "$file" "$name")" -gt 1 ]; then err S1 "$label: $name aparece más de una vez (Podman usa la última; una sola aparición)."; fi
    done
    sslmode="$(env_val "$file" DB_SSLMODE)"
    if [ "$(env_count "$file" DB_SSLMODE)" -gt 1 ]; then err S1 "$label: DB_SSLMODE aparece más de una vez (una sola aparición)."; fi
    case "$sslmode" in
        require | verify-ca | verify-full) ;;
        *) err S1 "$label: DB_SSLMODE debe ser require, verify-ca o verify-full (vale «$sslmode»; OPEN-12-18 A)." ;;
    esac
}

# P1 · PostgreSQL (REQ-CORE-950, #28).
check_postgres() {
    file="$1/horarios-postgres.container"
    [ -f "$file" ] || return 0
    label=horarios-postgres.container
    databases="$(env_val "$file" HORARIOS_DATABASES)"
    main_db="$(env_val "$file" POSTGRES_DB)"
    if [ -z "$databases" ]; then err P1 "$label: HORARIOS_DATABASES debe estar fijado (si no, init-roles.sh crea también horarios_test)."; fi
    if body "$file" | grep -q 'horarios_test'; then err P1 "$label: menciona horarios_test (la base de despliegue es solo la de la aplicación)."; fi
    if [ "$databases" != "$main_db" ]; then err P1 "$label: HORARIOS_DATABASES («$databases») debe ser exactamente POSTGRES_DB («$main_db»)."; fi
    exec_line="$(key_vals "$file" Exec)"
    if [ "$(key_vals "$file" Exec | wc -l)" -ne 1 ]; then err P1 "$label: debe tener exactamente una línea Exec=."; fi
    # Ajustes de PostgreSQL: se comprueba el ÚLTIMO valor de cada uno (el servidor aplica el último «-c»), no la primera aparición.
    # INV-008: que el texto de las sentencias (con datos de salud o el motivo de una ausencia) no llegue al log del servidor.
    #   log_statement=none                  ninguna sentencia se registra de forma rutinaria.
    #   log_error_verbosity=terse           sin DETAIL, HINT, QUERY ni CONTEXT (ahí van valores de filas y parámetros).
    #   log_min_error_statement=panic|fatal por omisión es «error» y registra la sentencia COMPLETA de cada error; solo panic o fatal la
    #                                       dejan fuera (fatal/panic casi nunca ocurren en una sentencia). Exigirlo fijado es necesario.
    #   log_min_duration_statement, log_duration, ssl=off: prohibidos (los dos primeros registran sentencias o su traza; ssl=off rompe OPEN-12-18 A).
    if [ "$(pg_last "$file" log_statement)" != none ]; then err P1 "$label: Exec= debe llevar -c log_statement=none como último valor (nunca ddl, mod ni all)."; fi
    if printf '%s' "$exec_line" | grep -Eq 'log_statement=(all|ddl|mod)'; then err P1 "$label: log_statement admite sentencias (all, ddl o mod)."; fi
    if [ "$(pg_last "$file" ssl)" != on ]; then err P1 "$label: Exec= debe terminar con -c ssl=on (la API exige sslmode=require, OPEN-12-18 A; sin ssl=off posterior)."; fi
    if [ "$(pg_last "$file" log_error_verbosity)" != terse ]; then err P1 "$label: Exec= debe llevar -c log_error_verbosity=terse (INV-008: sin DETAIL, HINT, QUERY ni CONTEXT en el log)."; fi
    case "$(pg_last "$file" log_min_error_statement)" in
        panic | fatal) ;;
        *) err P1 "$label: Exec= debe fijar -c log_min_error_statement=panic (o fatal): por omisión el log lleva el texto de la sentencia de cada error (INV-008)." ;;
    esac
    for forbidden in log_min_duration_statement log_duration; do
        if [ -n "$(pg_last "$file" "$forbidden")" ]; then err P1 "$label: Exec= fija $forbidden (registra sentencias o su traza; INV-008)."; fi
    done
}

check_redis() {
    file="$1/horarios-redis.container"
    script="$1/redis/horarios-redis.sh"
    [ -f "$file" ] || return 0
    if body "$file" | grep -Eiq 'protected-mode|requirepass|--save'; then
        err P1 "horarios-redis.container: la configuración de Redis va en redis/horarios-redis.sh (la contraseña no pasa por la unidad)."
    fi
    [ -f "$script" ] || return 0
    if body "$script" | grep -Eiq 'protected-mode[[:space:]]+no|requirepass[[:space:]]+""|--requirepass'; then
        err P1 "redis/horarios-redis.sh: Redis sin contraseña o con la contraseña en la línea de órdenes."
    fi
    if ! body "$script" | grep -q '^requirepass '; then err P1 "redis/horarios-redis.sh: no configura requirepass."; fi
    if ! body "$script" | grep -q '/run/secrets/horarios-redis'; then err P1 "redis/horarios-redis.sh: no lee el secreto horarios-redis."; fi
}

# Consola de plataforma (OPEN-12-11 A, REQ-CORE-949): un guion, no una unidad.
# El «podman run» se analiza con una LISTA BLANCA de opciones (console_opts): lo que no usa el guion (--cap-add, --pid, --ipc, --device,
# --user, -v, --volume…) se rechaza, y cada opción admitida tiene un valor exacto. --secret se interpreta con «=» o con espacio.
check_consola() {
    file="$1/horarios-consola.sh"
    [ -f "$file" ] || return 0
    label=horarios-consola.sh
    unit=horarios-consola
    check_common_file "$file" "$label"
    opts="$(console_opts "$file")"
    if [ "$(printf '%s\n' "$opts" | grep -c .)" -eq 0 ]; then err Q5 "$label: no se encuentra «podman run» analizable."; fi
    if [ "$(body "$file" | grep -Ec '(^|[[:space:]])podman[[:space:]]+run([[:space:]]|$)')" -ne 1 ]; then err Q5 "$label: debe haber exactamente un «podman run»."; fi
    old_ifs="$IFS"
    IFS='
'
    for line in $(printf '%s\n' "$opts" | grep '^BAD'); do
        err Q5 "$label: opción de «podman run» fuera de la lista blanca: «${line#BAD	}» (privilegios, dispositivos, espacios de nombres, volúmenes o usuario; prohibido)."
    done
    tail_got="$(printf '%s\n' "$opts" | sed -n 's/^TAIL	//p')"
    if [ "$tail_got" != 'php artisan "$command" "$@"' ]; then err Q5 "$label: tras la imagen solo puede ir «php artisan \"\$command\" \"\$@\"» (va «$tail_got»)."; fi
    # Secretos: nombre, type y target exactos (una por opción; «--secret x» o «--secret=x»).
    secrets_list="$(printf '%s\n' "$opts" | sed -n 's/^--secret	//p')"
    actual="$(printf '%s\n' "$secrets_list" | sed 's/,.*//' | grep . | sort -u | tr '\n' ' ' | sed 's/ $//')"
    expected="$(secrets_of "$unit" | tr ' ' '\n' | sort -u | tr '\n' ' ' | sed 's/ $//')"
    if [ "$actual" != "$expected" ]; then err Q7 "$label: secretos [$actual] distintos de la matriz [$expected]."; fi
    for line in $secrets_list; do
        name="${line%%,*}"
        target="$(printf '%s' "$line" | sed -n 's/.*target=\([^,]*\).*/\1/p')"
        secret_type="$(printf '%s' "$line" | sed -n 's/.*type=\([^,]*\).*/\1/p')"
        want="$(target_of "$unit" "$name")"
        if [ "$target" != "$want" ]; then err Q7 "$label: el secreto $name debe llegar como «$want» (llega como «$target»)."; fi
        if [ "$secret_type" != env ]; then err Q7 "$label: el secreto $name debe ser type=env (es «$secret_type»)."; fi
    done
    IFS="$old_ifs"
    check_forbidden_credentials "$file" "$label" "$unit"
    # Valores exactos de las demás opciones.
    if [ "$(printf '%s\n' "$opts" | grep -c '^--network	horarios-net$')" -ne 1 ] || [ "$(printf '%s\n' "$opts" | grep -c '^--network	')" -ne 1 ]; then
        err Q3 "$label: debe usar exactamente un --network horarios-net (por nombre)."
    fi
    if [ "$(printf '%s\n' "$opts" | grep -c '^--security-opt	no-new-privileges$')" -ne 1 ] || [ "$(printf '%s\n' "$opts" | grep -c '^--security-opt	')" -ne 1 ]; then
        err H1 "$label: --security-opt solo puede ser no-new-privileges (nada de seccomp=unconfined, label=disable…) y debe estar."
    fi
    if [ "$(printf '%s\n' "$opts" | grep -c '^--cap-drop	ALL$')" -ne 1 ] || [ "$(printf '%s\n' "$opts" | grep -c '^--cap-drop	')" -ne 1 ]; then
        err H1 "$label: debe llevar exactamente un --cap-drop ALL."
    fi
    if [ "$(printf '%s\n' "$opts" | grep -c '^--tmpfs	/var/www/html/bootstrap/cache:')" -ne 1 ] || [ "$(printf '%s\n' "$opts" | grep -c '^--tmpfs	')" -ne 1 ]; then
        err C1 "$label: debe llevar exactamente un --tmpfs /var/www/html/bootstrap/cache."
    fi
    if [ "$(printf '%s\n' "$opts" | grep -c '^--env-file	"\{0,1\}\$env_file"\{0,1\}$')" -ne 1 ] || [ "$(printf '%s\n' "$opts" | grep -c '^--env-file	')" -ne 1 ]; then
        err S1 "$label: debe haber exactamente un --env-file \"\$env_file\" (un segundo fichero podría pisar valores fijos)."
    fi
    for pair in $(env_tokens "$file"); do
        check_env_pair "$label" "$pair"
    done
    check_app_fixed "$file" "$label"
    if ! body "$file" | grep -Eq -- '(^|[[:space:]])--rm([[:space:]]|$)'; then err Q5 "$label: el contenedor de la consola debe ser efímero (--rm)."; fi
    if body "$file" | grep -Eq -- '\.sock'; then err Q5 "$label: menciona un socket (prohibido el socket de Podman)."; fi
    # M4 · barrera del entorno instalado: el guion rechaza, antes de lanzar nada, un fichero con credenciales de rol o variables de cliente.
    guard='DB_(OWNER|PLATFORM|RESOLVER)_|DB_UR[L]|PG|POSTGRES_'
    guard_line="$(body "$file" | grep -nF -- "$guard" | head -n 1 | cut -d: -f1)"
    run_line="$(body "$file" | grep -nE '(^|[[:space:]])podman[[:space:]]+run([[:space:]]|$)' | head -n 1 | cut -d: -f1)"
    if [ -z "$guard_line" ] || [ -z "$run_line" ] || [ "$guard_line" -ge "$run_line" ]; then
        err Q7 "$label: falta, antes del «podman run», la barrera que rechaza un fichero de entorno con credenciales de rol, DB_URL, PG* o POSTGRES_* (M4)."
    elif ! body "$file" | sed -n "$((guard_line + 1)),$((guard_line + 3))p" | grep -Eq '^[[:space:]]*exit[[:space:]]+[1-9]'; then
        err Q7 "$label: la barrera del fichero de entorno no termina con exit (M4)."
    fi
}

check_env_templates() {
    for template in "$1"/entorno/*.env.example; do
        [ -f "$template" ] || continue
        label="entorno/$(basename "$template")"
        check_common_file "$template" "$label"
        for line in $(body "$template" | tr ' ' '\037'); do
            line="$(printf '%s' "$line" | tr '\037' ' ')"
            case "$line" in
                *=*) ;;
                *)
                    err Q8 "$label: línea que no es NOMBRE=<marcador>: «$line»."
                    continue
                    ;;
            esac
            case "${line%%=*}" in
                DB_OWNER_* | DB_PLATFORM_* | DB_RESOLVER_* | DB_URL | PG* | POSTGRES_*)
                    err Q7 "$label: ${line%%=*} no puede estar en el fichero de entorno (las credenciales de rol llegan como secretos; REQ-CORE-932)."
                    ;;
            esac
            value="${line#*=}"
            if ! is_marker "$value"; then err Q8 "$label: ${line%%=*} lleva un valor y no un marcador <…> (las plantillas no llevan valores)."; fi
        done
    done
}

# T1 · Traefik con configuración en fichero y sin socket (OPEN-12-04 A).
check_traefik() {
    static="$1/traefik/traefik.yml"
    dynamic="$1/traefik/dinamico.yml"
    for f in "$static" "$dynamic"; do
        [ -f "$f" ] || continue
        check_common_file "$f" "traefik/$(basename "$f")"
        if body "$f" | grep -Eiq 'endpoint:|\.sock|unix://|/var/run|/run/'; then
            err T1 "traefik/$(basename "$f"): usa un socket (prohibido el socket de Podman)."
        fi
    done
    if [ -f "$static" ] && body "$static" | grep -Eiq '^[[:space:]]*(docker|podman|swarm|kubernetes[a-z]*|consul[a-z]*|etcd|redis|http|marathon|rancher|ecs|nomad):[[:space:]]*($|\{)'; then
        err T1 "traefik/traefik.yml: usa un proveedor distinto del fichero (prohibido el descubrimiento por socket)."
    fi
    if [ -f "$static" ] && ! body "$static" | grep -Eq '^[[:space:]]+file:[[:space:]]*$'; then err T1 "traefik/traefik.yml: falta el proveedor de fichero (providers.file)."; fi
    if [ -f "$dynamic" ]; then
        for target in horarios-api:8000 horarios-web:8080; do
            if ! body "$dynamic" | grep -Fq "http://$target"; then err T1 "traefik/dinamico.yml: falta el destino por nombre http://$target."; fi
        done
        if ! body "$dynamic" | grep -Fq 'PathPrefix(`/api/`)'; then err T1 "traefik/dinamico.yml: falta la ruta /api hacia la API."; fi
    fi
}

check_inventory() {
    dir="$1"
    for unit in $units; do
        [ -f "$dir/$unit.container" ] || err INV "falta la unidad $unit.container (REQ-CORE-945)."
    done
    for file in $companions; do
        [ -f "$dir/$file" ] || err INV "falta $file."
    done
    for extra in "$dir"/*.network "$dir"/*.volume "$dir"/*.pod "$dir"/*.kube "$dir"/*.build "$dir"/*.image; do
        [ -e "$extra" ] || continue
        err Q3 "$(basename "$extra"): ninguna unidad crea redes ni volúmenes (la red se crea una vez, fuera del ciclo de vida; DEC-171)."
    done
}

check_dir() {
    dir="$1"
    check_inventory "$dir"
    for file in "$dir"/*.container; do
        [ -f "$file" ] || continue
        check_unit "$file" "$(basename "$file" .container)"
    done
    check_consola "$dir"
    check_postgres "$dir"
    check_redis "$dir"
    check_env_templates "$dir"
    check_traefik "$dir"
    # Coherencia de la base de datos entre PostgreSQL y las unidades de la API.
    if [ -f "$dir/horarios-postgres.container" ] && [ -f "$dir/horarios-api.container" ]; then
        if [ "$(env_val "$dir/horarios-postgres.container" HORARIOS_DATABASES)" != "$(env_val "$dir/horarios-api.container" DB_DATABASE)" ]; then
            err P1 "DB_DATABASE de la API distinto de HORARIOS_DATABASES de PostgreSQL."
        fi
    fi
    for file in "$dir"/redis/*.sh; do
        [ -f "$file" ] && check_common_file "$file" "redis/$(basename "$file")"
    done
}

# --- Q10 · generador ------------------------------------------------------------------------------------------------------------

find_generator() {
    if [ -n "${QUADLET_GENERATOR:-}" ]; then
        printf '%s' "$QUADLET_GENERATOR"
        return 0
    fi
    for candidate in /usr/lib/systemd/system-generators/podman-system-generator /usr/libexec/podman/quadlet /usr/lib/podman/quadlet /usr/local/libexec/podman/quadlet; do
        if [ -x "$candidate" ]; then
            printf '%s' "$candidate"
            return 0
        fi
    done
    return 1
}

generate() {
    dir="$1"
    if ! generator="$(find_generator)"; then
        err Q10 "no se encuentra el generador de Quadlet de Podman (QUADLET_GENERATOR o instalar podman)."
        return 0
    fi
    if [ -z "${QUADLET_GENERATOR:-}" ]; then
        version="$(podman --version 2> /dev/null || true)"
        echo "quadlet-lint: $version; generador $generator" >&2
        major="$(printf '%s' "$version" | sed -n 's/^[^0-9]*\([0-9]\{1,\}\)\..*/\1/p')"
        minimum="${QUADLET_MIN_PODMAN_MAJOR:-5}"
        if [ -z "$major" ] || [ "$major" -lt "$minimum" ]; then
            err Q10 "Podman «$version» es anterior a la versión mínima $minimum (las unidades usan Notify=healthy y Secret=type=env)."
            return 0
        fi
    fi
    output="$(QUADLET_UNIT_DIRS="$dir" "$generator" -dryrun -user 2>&1)" || {
        printf '%s\n' "$output" >&2
        err Q10 "el generador de Quadlet rechaza las unidades."
        return 0
    }
    for unit in $units; do
        if ! printf '%s' "$output" | grep -Fq "$unit.service"; then err Q10 "el generador no produjo $unit.service."; fi
    done
    if [ "${QUADLET_PRINT:-0}" = 1 ]; then printf '%s\n' "$output"; fi
}

# El generador debe RECHAZAR una clave desconocida (§9). Solo con Podman real.
generator_control() {
    work="$(mktemp -d)"
    trap 'rm -rf "$work"' EXIT
    cp -R "$default_dir" "$work/q"
    rm -rf "$work/q/lint"
    before=$failures
    generate "$work/q"
    if [ "$failures" -ne "$before" ]; then
        echo "quadlet-lint: el generador rechaza las unidades limpias (no es un problema del control; corrige las unidades)." >&2
        return 0
    fi
    awk '{print} /^\[Container\]$/ && !done {print "ClaveInexistenteParaElControl=1"; done=1}' "$work/q/horarios-web.container" > "$work/q/horarios-web.container.tmp"
    mv "$work/q/horarios-web.container.tmp" "$work/q/horarios-web.container"
    before=$failures
    generate "$work/q"
    if [ "$failures" -eq "$before" ]; then
        err Q10 "el generador ACEPTÓ una clave desconocida: no se puede confiar en él como control (REQ-CORE-951)."
    else
        failures=$before
        echo "quadlet-lint: el generador rechaza una clave desconocida (control positivo de Q10)."
    fi
}

# --- Control positivo ----------------------------------------------------------------------------------------------------------

run_check() {
    check_dir "$1" 2>&1
}

control() {
    work="$(mktemp -d)"
    trap 'rm -rf "$work"' EXIT
    q="$work/q"
    problems=0

    fresh() {
        rm -rf "$q"
        cp -R "$default_dir" "$q"
        rm -rf "$q/lint"
    }
    # sub FICHERO EXPRESIÓN-sed
    sub() {
        sed "$2" "$q/$1" > "$q/$1.tmp"
        mv "$q/$1.tmp" "$q/$1"
    }
    # add_after FICHERO REGEX LÍNEA
    add_after() {
        awk -v re="$2" -v add="$3" '{print} $0 ~ re && !done {print add; done=1}' "$q/$1" > "$q/$1.tmp"
        mv "$q/$1.tmp" "$q/$1"
    }
    del() {
        grep -v "$2" "$q/$1" > "$q/$1.tmp" || true
        mv "$q/$1.tmp" "$q/$1"
    }
    # expect_red REGLA DESCRIPCIÓN COMANDO…  (el comando sabotea la copia fresca)
    expect_red() {
        rule="$1"
        what="$2"
        shift 2
        fresh
        cp -R "$q" "$work/before"
        "$@"
        if diff -rq "$work/before" "$q" > /dev/null 2>&1; then
            echo "Control: el sabotaje «$what» no cambió nada (no prueba nada)." >&2
            problems=$((problems + 1))
        else
            status=0
            out="$(check_dir_isolated "$q")" || status=$?
            if [ "$status" != 1 ] || ! printf '%s' "$out" | grep -Fq "[$rule]"; then
                echo "Control: el sabotaje «$what» debía poner en rojo [$rule] y dio estado $status:" >&2
                printf '%s\n' "$out" >&2
                problems=$((problems + 1))
            else
                echo "  rojo [$rule] · $what"
            fi
        fi
        rm -rf "$work/before"
    }

    # Positivo: la copia limpia pasa.
    fresh
    status=0
    out="$(check_dir_isolated "$q")" || status=$?
    if [ "$status" != 0 ]; then
        echo "Control positivo: las unidades limpias DEBEN pasar y no pasan:" >&2
        printf '%s\n' "$out" >&2
        exit 1
    fi
    echo "Control positivo: las unidades limpias pasan todas las reglas."

    expect_red Q1 "Requires= en la API" add_after horarios-api.container '^Wants=' 'Requires=horarios-postgres.service'
    expect_red Q1 "BindsTo= en el worker" add_after horarios-worker.container '^Wants=' 'BindsTo=horarios-redis.service'
    expect_red Q1 "falta After= en la API" del horarios-api.container '^After='
    expect_red Q1 "falta Wants= en el punto de entrada" del horarios-entrada.container '^Wants='
    expect_red W1 "la web depende de la API" add_after horarios-web.container '^Description=' 'Wants=horarios-api.service'
    expect_red Q2 "127.0.0.1 fuera de un HealthCmd" add_after horarios-api.container '^Image=' 'Environment=EXTRA=127.0.0.1'
    expect_red Q2 "IPv4 en una unidad" add_after horarios-api.container '^Image=' 'Environment=EXTRA=10.89.20.5'
    expect_red Q2 "IPv6 en Traefik" sub traefik/dinamico.yml 's#http://horarios-api:8000#http://[fe80::1]:8000#'
    expect_red Q3 "red como unidad .network" sub horarios-api.container 's#^Network=horarios-net$#Network=horarios-net.network#'
    expect_red Q3 "existe una unidad .network" sh -c ": > \"$q/horarios-net.network\""
    expect_red Q4 "web sin HealthCmd" del horarios-web.container '^HealthCmd='
    expect_red Q4 "API sin Notify=healthy" del horarios-api.container '^Notify='
    expect_red Q5 "volumen sin :Z" sub horarios-postgres.container 's#:/var/lib/postgresql:Z#:/var/lib/postgresql#'
    expect_red Q5 "Privileged=true" add_after horarios-worker.container '^Image=' 'Privileged=true'
    expect_red Q5 "socket de Podman montado" add_after horarios-entrada.container '^Volume=' 'Volume=/run/podman/podman.sock:/var/run/docker.sock:Z'
    expect_red Q5 "PodmanArgs=--privileged" add_after horarios-redis.container '^Image=' 'PodmanArgs=--privileged'
    expect_red Q5 "consola privilegiada" sub horarios-consola.sh 's#exec podman run --rm#exec podman run --privileged --rm#'
    expect_red T1 "Traefik con proveedor docker" add_after traefik/traefik.yml '^providers:' '  docker: {}'
    expect_red T1 "Traefik con socket" add_after traefik/traefik.yml '^providers:' '  endpoint: unix:///run/podman/podman.sock'
    expect_red T1 "Traefik sin ruta /api" sub traefik/dinamico.yml 's#PathPrefix(`/api/`)#PathPrefix(`/otra/`)#'
    expect_red Q6 "imagen sin digest (etiqueta móvil)" sub horarios-redis.container 's#@sha256:[0-9a-f]\{64\}$##'
    expect_red Q6 "imagen :latest con digest" sub horarios-postgres.container 's#postgres:19.0@#postgres:latest@#'
    expect_red Q6 "imagen de servicio con el marcador de digest" sub horarios-postgres.container 's#@sha256:[0-9a-f]\{64\}$#@sha256:0000000000000000000000000000000000000000000000000000000000000000#'
    expect_red Q6 "AutoUpdate=registry" add_after horarios-api.container '^Image=' 'AutoUpdate=registry'
    expect_red Q7 "API con el secreto de owner" add_after horarios-api.container '^Secret=horarios-app-key' 'Secret=horarios-db-owner,type=env,target=DB_OWNER_PASSWORD'
    expect_red Q7 "worker con el secreto de plataforma" add_after horarios-worker.container '^Secret=horarios-app-key' 'Secret=horarios-db-platform,type=env,target=DB_PLATFORM_PASSWORD'
    expect_red Q7 "planificador con el secreto de resolver" add_after horarios-scheduler.container '^Secret=horarios-app-key' 'Secret=horarios-db-resolver,type=env,target=DB_RESOLVER_PASSWORD'
    expect_red Q7 "migraciones con el secreto de la aplicación" add_after horarios-migrate.container '^Secret=horarios-app-key' 'Secret=horarios-db-app,type=env,target=DB_PASSWORD'
    expect_red Q7 "la API pierde el secreto de Redis" del horarios-api.container '^Secret=horarios-redis'
    expect_red Q7 "secreto de la aplicación con el destino del owner" sub horarios-api.container 's#target=DB_PASSWORD#target=DB_OWNER_PASSWORD#'
    expect_red Q7 "usuario de plataforma en el worker" add_after horarios-worker.container '^Image=' 'Environment=DB_PLATFORM_USERNAME=horarios_platform'
    expect_red Q7 "DB_URL en la API" add_after horarios-api.container '^Image=' 'Environment=DB_URL=pgsql-sintetico'
    expect_red Q7 "consola con el secreto de owner" add_after horarios-consola.sh '--secret horarios-app-key' '    --secret horarios-db-owner,type=env,target=DB_OWNER_PASSWORD \'
    expect_red Q7 "unidad fuera de la matriz" sh -c "cp \"$q/horarios-web.container\" \"$q/horarios-extra.container\""
    expect_red Q8 "contraseña con valor en Environment=" add_after horarios-api.container '^Image=' 'Environment=DB_PASSWORD=sintetico-no-real'
    expect_red Q8 "APP_KEY con valor en la plantilla" sh -c "printf 'APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=\n' >> \"$q/entorno/aplicacion.env.example\""
    expect_red Q8 "valor y no marcador en la plantilla" sub entorno/aplicacion.env.example 's#^APP_NAME=.*#APP_NAME=Nombre real#'
    expect_red Q9 "compose down en un guion" add_after horarios-consola.sh '^set -eu' 'podman compose down'
    expect_red H1 "sin NoNewPrivileges" del horarios-web.container '^NoNewPrivileges='
    expect_red H1 "sin DropCapability=ALL" del horarios-worker.container '^DropCapability='
    expect_red H1 "capacidad de más en el worker" add_after horarios-worker.container '^DropCapability=' 'AddCapability=SYS_ADMIN'
    expect_red S1 "sslmode prefer" sub horarios-worker.container 's#^Environment=DB_SSLMODE=require#Environment=DB_SSLMODE=prefer#'
    expect_red S1 "APP_DEBUG verdadero" sub horarios-api.container 's#^Environment=APP_DEBUG=false#Environment=APP_DEBUG=true#'
    expect_red S1 "caché en base de datos" sub horarios-scheduler.container 's#^Environment=CACHE_STORE=redis#Environment=CACHE_STORE=database#'
    expect_red S1 "sslmode prefer en la consola" sub horarios-consola.sh 's#-e DB_SSLMODE=require#-e DB_SSLMODE=prefer#'
    expect_red P1 "HORARIOS_DATABASES con horarios_test" sub horarios-postgres.container 's#^Environment=HORARIOS_DATABASES=horarios$#Environment=HORARIOS_DATABASES=horarios horarios_test#'
    expect_red P1 "HORARIOS_DATABASES sin fijar" del horarios-postgres.container '^Environment=HORARIOS_DATABASES='
    expect_red P1 "log_statement=all" sub horarios-postgres.container 's#log_statement=none#log_statement=all#'
    expect_red P1 "sin ssl=on" sub horarios-postgres.container 's# -c ssl=on##'
    expect_red P1 "PostgreSQL publicado al host" add_after horarios-postgres.container '^Image=' 'PublishPort=5432:5432'
    expect_red P1 "Redis publicado al host" add_after horarios-redis.container '^Image=' 'PublishPort=6379:6379'
    expect_red P1 "Redis sin contraseña" sub redis/horarios-redis.sh 's#^requirepass .*#protected-mode no#'
    expect_red C1 "migraciones sin tmpfs de cachés" del horarios-migrate.container '^Tmpfs='
    expect_red C1 "caché persistente en un volumen" add_after horarios-api.container '^Image=' 'Volume=horarios-cache:/var/www/html/bootstrap/cache:Z'
    expect_red C1 "consola sin tmpfs de cachés" del horarios-consola.sh 'tmpfs /var/www/html/bootstrap/cache'
    expect_red INV "falta la unidad del worker" rm "$q/horarios-worker.container"
    expect_red INV "falta la configuración de Traefik" rm "$q/traefik/dinamico.yml"
    expect_red INV "falta la consola de plataforma" rm "$q/horarios-consola.sh"

    # M1 · lista blanca de orígenes de volumen.
    expect_red Q5 "volumen /run:/r:Z" add_after horarios-web.container '^Image=' 'Volume=/run:/r:Z'
    expect_red Q5 "volumen /var/run:/r:Z" add_after horarios-web.container '^Image=' 'Volume=/var/run:/r:Z'
    expect_red Q5 "volumen %t/podman:/p:Z" add_after horarios-web.container '^Image=' 'Volume=%t/podman:/p:Z'
    expect_red Q5 "volumen raíz /:/h:Z" add_after horarios-web.container '^Image=' 'Volume=/:/h:Z'
    expect_red Q5 "volumen relativo que sube con .." add_after horarios-web.container '^Image=' 'Volume=./../x:/x:Z'
    expect_red Q5 "volumen que no es horarios-*" add_after horarios-web.container '^Image=' 'Volume=otro-volumen:/x:Z'
    # M2 · consola: lista blanca de opciones de «podman run», --secret tolerante y comprobado.
    expect_red Q5 "consola con --cap-add ALL" sub horarios-consola.sh 's#--cap-drop ALL#--cap-drop ALL --cap-add ALL#'
    expect_red Q5 "consola con --pid=host" add_after horarios-consola.sh '--network horarios-net' '    --pid=host \'
    expect_red Q5 "consola con --ipc=host" add_after horarios-consola.sh '--network horarios-net' '    --ipc=host \'
    expect_red Q5 "consola con --device" add_after horarios-consola.sh '--network horarios-net' '    --device /dev/kmsg \'
    expect_red Q5 "consola con --user 0" add_after horarios-consola.sh '--network horarios-net' '    --user 0 \'
    expect_red Q5 "consola con -v/run:/r sin espacio" add_after horarios-consola.sh '--network horarios-net' '    -v/run:/r \'
    expect_red H1 "consola con seccomp=unconfined" sub horarios-consola.sh 's#--security-opt no-new-privileges#--security-opt no-new-privileges --security-opt seccomp=unconfined#'
    expect_red Q7 "consola con --secret= (owner con destino FOO)" add_after horarios-consola.sh '--secret horarios-app-key' '    --secret=horarios-db-owner,type=env,target=FOO \'
    expect_red Q7 "consola con dos --secret en una línea" sub horarios-consola.sh 's#--secret horarios-app-key,type=env,target=APP_KEY#--secret horarios-app-key,type=env,target=APP_KEY --secret=horarios-db-owner,type=env,target=DB_OWNER_PASSWORD#'
    expect_red Q7 "consola con un secreto que no es type=env" sub horarios-consola.sh 's#horarios-db-resolver,type=env,#horarios-db-resolver,type=mount,#'
    expect_red Q7 "consola con un secreto cuyo destino cambia" sub horarios-consola.sh 's#target=DB_PLATFORM_PASSWORD#target=DB_PASSWORD#'
    expect_red Q5 "consola con una orden distinta tras la imagen" sub horarios-consola.sh 's#php artisan "$command" "$@"#sh -c "$command"#'
    expect_red Q3 "consola con --network host" sub horarios-consola.sh 's#--network horarios-net#--network=host#'
    expect_red S1 "consola con APP_DEBUG duplicado" sub horarios-consola.sh 's#-e APP_DEBUG=false#-e APP_DEBUG=false -e APP_DEBUG=true#'
    expect_red S1 "consola con un segundo --env-file" sub horarios-consola.sh 's#--env-file "$env_file"#--env-file "$env_file" --env-file /tmp/otro.env#'
    # M4 · barrera del fichero de entorno instalado.
    expect_red Q7 "consola sin la barrera del fichero de entorno" sub horarios-consola.sh 's#DB_UR\[L\]#DB_X#'
    expect_red Q7 "consola cuya barrera no termina" sub horarios-consola.sh 's#^    exit 1$#    true#'
    expect_red Q7 "DB_OWNER_PASSWORD en la plantilla del entorno" sh -c "printf 'DB_OWNER_PASSWORD=<valor>\n' >> \"$q/entorno/aplicacion.env.example\""
    expect_red Q7 "POSTGRES_PASSWORD en la plantilla del entorno" sh -c "printf 'POSTGRES_PASSWORD=<valor>\n' >> \"$q/entorno/aplicacion.env.example\""
    # M3 · valores fijos: una sola aparición, un solo EnvironmentFile, varios pares por línea.
    expect_red S1 "APP_DEBUG duplicado en la API" add_after horarios-api.container '^Environment=APP_DEBUG=false' 'Environment=APP_DEBUG=true'
    expect_red S1 "APP_DEBUG verdadero tras un par en la misma línea" sub horarios-worker.container 's#^Environment=APP_DEBUG=false#Environment=APP_DEBUG=false OTRA=1 APP_DEBUG=true#'
    expect_red S1 "DB_SSLMODE duplicado" add_after horarios-scheduler.container '^Environment=DB_SSLMODE=require' 'Environment=DB_SSLMODE=prefer'
    expect_red Q8 "segundo EnvironmentFile" add_after horarios-api.container '^EnvironmentFile=' 'EnvironmentFile=entorno/otro.env'
    expect_red Q8 "contraseña con valor en un segundo par de la línea" sub horarios-worker.container 's#^Environment=APP_DEBUG=false#Environment=APP_DEBUG=false DB_PASSWORD=sintetico-no-real#'
    # M5 · PostgreSQL: el texto de las sentencias no llega al log (INV-008).
    expect_red P1 "sin log_error_verbosity=terse" sub horarios-postgres.container 's# -c log_error_verbosity=terse##'
    expect_red P1 "log_error_verbosity=verbose al final" sub horarios-postgres.container 's#-c log_min_error_statement=panic#-c log_min_error_statement=panic -c log_error_verbosity=verbose#'
    expect_red P1 "sin log_min_error_statement" sub horarios-postgres.container 's# -c log_min_error_statement=panic##'
    expect_red P1 "log_min_error_statement=error" sub horarios-postgres.container 's#log_min_error_statement=panic#log_min_error_statement=error#'
    expect_red P1 "log_min_duration_statement" sub horarios-postgres.container 's#-c log_statement=none#-c log_statement=none -c log_min_duration_statement=0#'
    expect_red P1 "log_duration=on" sub horarios-postgres.container 's#-c log_statement=none#-c log_statement=none -c log_duration=on#'
    expect_red P1 "ssl=off posterior a ssl=on" sub horarios-postgres.container 's#-c log_statement=none#-c log_statement=none -c ssl=off#'
    expect_red P1 "log_statement=all posterior a none" sub horarios-postgres.container 's#-c log_statement=none#-c log_statement=none -c log_statement=all#'
    # Claves vetadas, User= y Exec= de las unidades.
    expect_red Q5 "GlobalArgs=" add_after horarios-web.container '^Image=' 'GlobalArgs=--log-level=debug'
    expect_red Q5 "SeccompProfile=" add_after horarios-web.container '^Image=' 'SeccompProfile=unconfined'
    expect_red Q5 "Sysctl=" add_after horarios-web.container '^Image=' 'Sysctl=net.ipv4.ip_forward=1'
    expect_red Q5 "Unmask=" add_after horarios-web.container '^Image=' 'Unmask=ALL'
    expect_red Q5 "ExecStartPre=" add_after horarios-web.container '^Image=' 'ExecStartPre=/bin/true'
    expect_red Q5 "User=root en la API" add_after horarios-api.container '^Image=' 'User=0'
    expect_red Q5 "User= de Redis cambiado" sub horarios-redis.container 's#^User=redis#User=root#'
    expect_red Q5 "Exec= del worker cambiado" sub horarios-worker.container 's#queue:work#tinker#'
    expect_red Q5 "Exec= del planificador cambiado" sub horarios-scheduler.container 's#schedule:work#queue:work#'
    expect_red Q5 "Exec= de Redis cambiado" sub horarios-redis.container 's#horarios-redis.sh serve#horarios-redis.sh health#'
    expect_red Q7 "secreto del worker que no es type=env" sub horarios-worker.container 's#^Secret=horarios-db-app,type=env#Secret=horarios-db-app,type=mount#'

    # --release: el marcador de digest y <propietario> solo valen en el repositorio.
    fresh
    status=0
    out="$(release=1 check_dir_isolated "$q")" || status=$?
    if [ "$status" != 1 ] || ! printf '%s' "$out" | grep -Fq '[Q6]'; then
        echo "Control: --release debía rechazar el marcador de digest [Q6] y dio estado $status." >&2
        problems=$((problems + 1))
    else
        echo "  rojo [Q6] · --release con el marcador de digest"
    fi

    # Q10 (plumbing; el generador real solo en CI): el lint falla si el generador falla y pasa si acepta.
    fresh
    printf '#!/bin/sh\nfor u in %s; do echo "---$u.service---"; done\nexit 0\n' "$units" > "$work/generador-ok.sh"
    printf '#!/bin/sh\necho "unsupported key" >&2\nexit 1\n' > "$work/generador-rojo.sh"
    chmod +x "$work/generador-ok.sh" "$work/generador-rojo.sh"
    status=0
    out="$(QUADLET_GENERATOR="$work/generador-ok.sh" generate_isolated "$q")" || status=$?
    if [ "$status" != 0 ]; then
        echo "Control: un generador que acepta debía pasar Q10 y dio $status:" >&2
        printf '%s\n' "$out" >&2
        problems=$((problems + 1))
    fi
    status=0
    out="$(QUADLET_GENERATOR="$work/generador-rojo.sh" generate_isolated "$q")" || status=$?
    if [ "$status" != 1 ] || ! printf '%s' "$out" | grep -Fq '[Q10]'; then
        echo "Control: un generador que falla debía poner en rojo [Q10] y dio $status." >&2
        problems=$((problems + 1))
    else
        echo "  rojo [Q10] · el generador rechaza una unidad"
    fi

    if [ "$problems" -ne 0 ]; then
        echo "Control positivo: $problems comprobaciones fallaron." >&2
        exit 1
    fi
    echo "Control positivo: todas las reglas fallan ante su sabotaje."
}

# Ejecutan una comprobación contando sus fallos en un subproceso aparte (para poder capturar su salida y su estado).
check_dir_isolated() {
    (
        failures=0
        check_dir "$1"
        [ "$failures" -eq 0 ]
    ) 2>&1
}

generate_isolated() {
    (
        failures=0
        generate "$1"
        [ "$failures" -eq 0 ]
    ) 2>&1
}

# --- Entrada ------------------------------------------------------------------------------------------------------------------

release=0
mode="${1:-}"
[ "$#" -gt 0 ] && shift

case "$mode" in
    check)
        if [ "${1:-}" = --release ]; then
            release=1
            shift
        fi
        dir="${1:-$default_dir}"
        [ -d "$dir" ] || {
            echo "quadlet-lint: no existe el directorio $dir" >&2
            exit 2
        }
        check_dir "$dir"
        ;;
    control)
        control
        exit 0
        ;;
    generate)
        dir="${1:-$default_dir}"
        generate "$dir"
        ;;
    generator-control)
        generator_control
        ;;
    *)
        echo "uso: quadlet-lint.sh <check [--release] [dir] | control | generate [dir] | generator-control>" >&2
        exit 2
        ;;
esac

if [ "$failures" -ne 0 ]; then
    echo "quadlet-lint: $failures regla(s) incumplida(s)." >&2
    exit 1
fi
echo "quadlet-lint: ${mode} correcto."
