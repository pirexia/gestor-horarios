#!/usr/bin/env bash
# Roles de PostgreSQL, esquema `app` y función de contexto de organización (ADR-002 §2 y §3, paso 0.7).
#
# Un solo script para todos los sitios donde nace una base de datos:
#   - compose.yaml: la imagen lo ejecuta una sola vez al crear el volumen (/docker-entrypoint-initdb.d).
#   - CI: paso explícito de ci-api.yml (los servicios no montan ficheros antes del checkout).
#   - Un volumen ya existente: se aplica a mano (SYSADMIN.md §5). Es idempotente.
#
# Debe ejecutarlo un superusuario (el de arranque de la imagen). Ningún proceso de la aplicación lo es.
#
# Entrada (variables de entorno, nunca en Git):
#   HORARIOS_OWNER_PASSWORD, HORARIOS_APP_PASSWORD, HORARIOS_PLATFORM_PASSWORD, HORARIOS_RESOLVER_PASSWORD   obligatorias
#   HORARIOS_DATABASES   bases a preparar, separadas por espacios. Si no se fija: $POSTGRES_DB y horarios_test.
#                        Si se fija, solo esas (horarios_test solo se crea si figura en la lista).
#   HORARIOS_CI          solo el valor `1`: admite contraseñas de menos de 16 caracteres (solo CI, con valores sintéticos);
#                        avisa por stderr cuando se usa. Cualquier otro valor es un error.
#   PGHOST, PGPORT, PGUSER, PGPASSWORD   conexión del superusuario (en la imagen: socket y $POSTGRES_USER)
set -euo pipefail

: "${HORARIOS_OWNER_PASSWORD:?falta HORARIOS_OWNER_PASSWORD}"
: "${HORARIOS_APP_PASSWORD:?falta HORARIOS_APP_PASSWORD}"
: "${HORARIOS_PLATFORM_PASSWORD:?falta HORARIOS_PLATFORM_PASSWORD}"
: "${HORARIOS_RESOLVER_PASSWORD:?falta HORARIOS_RESOLVER_PASSWORD}"

if [ -n "${HORARIOS_CI:-}" ] && [ "${HORARIOS_CI}" != "1" ]; then
    echo "init-roles.sh: HORARIOS_CI solo admite el valor 1 (se recibió otro)." >&2
    exit 1
fi

if [ "${HORARIOS_CI:-}" = "1" ]; then
    echo "init-roles.sh: AVISO: HORARIOS_CI=1, no se exige longitud mínima de contraseña (solo para CI con valores sintéticos)." >&2
else
    for name in HORARIOS_OWNER_PASSWORD HORARIOS_APP_PASSWORD HORARIOS_PLATFORM_PASSWORD HORARIOS_RESOLVER_PASSWORD; do
        value="${!name}"
        if [ "${#value}" -lt 16 ]; then
            echo "init-roles.sh: ${name} debe tener al menos 16 caracteres (p. ej. openssl rand -hex 16)." >&2
            exit 1
        fi
    done
fi

export PGUSER="${PGUSER:-${POSTGRES_USER:-postgres}}"
export PGOPTIONS="-c client_min_messages=warning"
databases="${HORARIOS_DATABASES:-${POSTGRES_DB:-horarios} horarios_test}"

psql_run() {
    psql --no-psqlrc --quiet -v ON_ERROR_STOP=1 "$@"
}

# 1. Roles (del clúster). Los atributos se reafirman en cada ejecución.
psql_run -d postgres <<'SQL'
\getenv owner_pw HORARIOS_OWNER_PASSWORD
\getenv app_pw HORARIOS_APP_PASSWORD
\getenv platform_pw HORARIOS_PLATFORM_PASSWORD
\getenv resolver_pw HORARIOS_RESOLVER_PASSWORD

-- Las contraseñas no deben acabar en el registro del servidor: ni la sentencia ALTER ROLE (log_statement=ddl|all) ni
-- la que acompaña a un error (log_min_error_statement). Solo afecta a esta sesión; la fija un superusuario.
SET log_statement = 'none';
SET log_min_error_statement = 'panic';

SELECT format('CREATE ROLE %I', r) FROM unnest(ARRAY['horarios_owner', 'horarios_app', 'horarios_platform', 'horarios_resolver']) AS r
WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = r) \gexec

-- horarios_owner: solo migraciones. Sin SUPERUSER ni BYPASSRLS: FORCE RLS también le alcanza.
SELECT format('ALTER ROLE horarios_owner LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB NOREPLICATION PASSWORD %L', :'owner_pw') \gexec
-- Tope de espera de bloqueos de las migraciones (db M4): una migración que no consigue su bloqueo falla pronto en vez de
-- encolarse detrás de una transacción larga y bloquear a todos los demás. Se aplica a las sesiones NUEVAS.
ALTER ROLE horarios_owner SET lock_timeout = '10s';
-- horarios_app: API, worker y toda la suite de tests.
SELECT format('ALTER ROLE horarios_app LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB NOREPLICATION PASSWORD %L', :'app_pw') \gexec
-- Topes de sesión de horarios_app (db H6, REQ-CORE-011): con una transacción por job (`runFor()`), un job colgado
-- retendría bloqueos y la fila reservada de `jobs`. Valores generosos: no se espera una sentencia de más de unos
-- segundos ni una transacción ociosa de minutos. No afectan a las migraciones (horarios_owner) ni a la plataforma.
-- Un job pesado se trocea en lotes cortos; no se sube el tope. Se aplican a las sesiones NUEVAS.
ALTER ROLE horarios_app SET idle_in_transaction_session_timeout = '5min';
ALTER ROLE horarios_app SET statement_timeout = '5min';
-- horarios_platform: solo comandos, tareas y jobs de plataforma; nunca una petición HTTP.
SELECT format('ALTER ROLE horarios_platform LOGIN NOSUPERUSER BYPASSRLS NOCREATEROLE NOCREATEDB NOREPLICATION PASSWORD %L', :'platform_pw') \gexec
-- Tope de sentencia de plataforma (poda y purga de colas recorren tablas sin índice por organización): más holgado que el
-- de horarios_app, pero acotado. Se aplica a las sesiones NUEVAS.
ALTER ROLE horarios_platform SET statement_timeout = '15min';
-- Como horarios_app: una transacción ociosa de plataforma retendría bloqueos de las tablas de colas.
ALTER ROLE horarios_platform SET idle_in_transaction_session_timeout = '5min';
-- horarios_resolver (cuarto rol, D-50, DEC-52 y DEC-75): solo traduce el public_id de una organización, solo en consola.
-- BYPASSRLS porque la raíz tiene RLS forzada y el resolutor trabaja sin contexto; lo limita el privilegio por columnas
-- (`SELECT (id, public_id)` en `organizations`, que concede la migración de la tabla). No es propietario de nada.
SELECT format('ALTER ROLE horarios_resolver LOGIN NOSUPERUSER BYPASSRLS NOCREATEROLE NOCREATEDB NOREPLICATION PASSWORD %L', :'resolver_pw') \gexec
-- Topes del resolutor: solo hace una lectura de una fila por índice, desde un comando de consola. Más estrictos que los de
-- horarios_app (5min) y horarios_platform (15min), porque ningún uso legítimo se acerca: 30 s por sentencia, 1 min de
-- transacción ociosa y 10 conexiones simultáneas (de sobra para los comandos y la suite, y un tope si se filtra la
-- credencial de un rol con BYPASSRLS). Se aplican a las sesiones NUEVAS.
ALTER ROLE horarios_resolver CONNECTION LIMIT 10;
ALTER ROLE horarios_resolver SET statement_timeout = '30s';
ALTER ROLE horarios_resolver SET idle_in_transaction_session_timeout = '1min';

-- Las bases de mantenimiento no son de la aplicación: sin CONNECT para PUBLIC, ninguno de los cuatro roles entra en ellas.
-- El superusuario (este script, la imagen, CI) no se ve afectado, y las bases nuevas no heredan la ACL de template1.
REVOKE CONNECT ON DATABASE postgres, template1 FROM PUBLIC;
SQL

# 2. Cada base de datos: propietario, acceso, esquema `app`, función y privilegios por defecto.
for db in $databases; do
    psql_run -d postgres -v db="$db" <<'SQL'
SELECT format('CREATE DATABASE %I OWNER horarios_owner', :'db')
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = :'db') \gexec
SELECT format('ALTER DATABASE %I OWNER TO horarios_owner', :'db') \gexec
-- Sin PUBLIC: ni CONNECT ni TEMPORARY para quien no sea uno de los tres roles.
SELECT format('REVOKE ALL ON DATABASE %I FROM PUBLIC', :'db') \gexec
SELECT format('GRANT CONNECT ON DATABASE %I TO horarios_app, horarios_platform, horarios_resolver', :'db') \gexec
SQL

    psql_run -d "$db" <<'SQL'
-- El esquema y la función son propiedad de horarios_owner (REQ-CORE-030).
SET ROLE horarios_owner;
CREATE SCHEMA IF NOT EXISTS app;

-- Sin contexto (variable nunca fijada, fuera de la transacción o limpiada) devuelve NULL: ninguna fila.
CREATE OR REPLACE FUNCTION app.current_organization_id() RETURNS bigint
    LANGUAGE sql STABLE PARALLEL SAFE
AS $$ SELECT nullif(current_setting('app.organization_id', true), '')::bigint $$;
RESET ROLE;

-- horarios_resolver no usa el esquema `app` (ni la función de contexto): solo `public`.
GRANT USAGE ON SCHEMA app TO horarios_app, horarios_platform;
GRANT USAGE ON SCHEMA public TO horarios_app, horarios_platform, horarios_resolver;

-- Privilegios EXPLÍCITOS, sin valores por defecto (spec 0.8 DEC-82, DEC-86 y DEC-88; ADR-003 §7). Una tabla nueva nace
-- inaccesible para la aplicación hasta que su migración (o el ayudante OrganizationSchema) conceda lo mínimo: falla en
-- cerrado. Sobre una base ya inicializada, el REVOKE retira las entradas de pg_default_acl que dejó la versión anterior
-- del script, pero NO retira lo ya concedido a las tablas existentes: eso lo reafirman las migraciones (idempotentes).
ALTER DEFAULT PRIVILEGES FOR ROLE horarios_owner IN SCHEMA public
    REVOKE ALL ON TABLES FROM horarios_app, horarios_platform, horarios_resolver;
ALTER DEFAULT PRIVILEGES FOR ROLE horarios_owner IN SCHEMA public
    REVOKE ALL ON SEQUENCES FROM horarios_app, horarios_platform, horarios_resolver;

-- Funciones (DEC-88): PostgreSQL concede EXECUTE a PUBLIC al crear una función. Ninguna función futura de horarios_owner
-- ni de horarios_platform (la del inicio de sesión del 1.2, SECURITY DEFINER) nace ejecutable por todos: cada una recibe
-- su GRANT EXECUTE explícito. No es por esquema: la concesión implícita a PUBLIC es global.
ALTER DEFAULT PRIVILEGES FOR ROLE horarios_owner REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;
ALTER DEFAULT PRIVILEGES FOR ROLE horarios_platform REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;

-- La función de contexto: EXECUTE explícito (ni PUBLIC ni horarios_resolver). horarios_owner es su propietario.
REVOKE EXECUTE ON FUNCTION app.current_organization_id() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION app.current_organization_id() TO horarios_app, horarios_platform;

-- Colas (db M2, issue #56): horarios_platform solo SELECT y DELETE en jobs, failed_jobs y job_batches. En un volumen NUEVO
-- las tablas no existen aún y lo fijan las migraciones 2026_12_04_000001 y 2026_12_05_000001 (explícito, sin valores por
-- defecto); al repetir este script sobre una base ya migrada, esto reafirma el recorte (idempotente).
DO $$
DECLARE t text;
BEGIN
    FOREACH t IN ARRAY ARRAY['jobs', 'failed_jobs', 'job_batches'] LOOP
        IF to_regclass('public.' || t) IS NOT NULL THEN
            EXECUTE format('REVOKE INSERT, UPDATE ON public.%I FROM horarios_platform', t);
        END IF;
    END LOOP;
    FOREACH t IN ARRAY ARRAY['jobs_id_seq', 'failed_jobs_id_seq'] LOOP
        IF to_regclass('public.' || t) IS NOT NULL THEN
            EXECUTE format('REVOKE USAGE, UPDATE ON SEQUENCE public.%I FROM horarios_platform', t);
        END IF;
    END LOOP;
END
$$;
SQL
done
