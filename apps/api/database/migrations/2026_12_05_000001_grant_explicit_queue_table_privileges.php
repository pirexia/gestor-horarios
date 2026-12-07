<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Propietario lógico: CORE (paso 0.8, DEC-65). Privilegios EXPLÍCITOS de las tablas de colas y de `migrations`
 * (spec 0.8 DEC-82, DEC-86 y §5.6; ADR-003 §7.4), sin tocar las migraciones ya aplicadas.
 *
 * Hasta aquí los privilegios de `jobs`, `job_batches`, `failed_jobs` y `migrations` salían de los valores por defecto
 * del script de roles (`ALTER DEFAULT PRIVILEGES`), que el 0.8 elimina: en una base nueva, sin esta migración,
 * `horarios_platform` se quedaría sin `SELECT`/`DELETE` y la poda y la purga de colas (REQ-CORE-045 y 046) fallarían.
 * Se fija exactamente el inventario de §5.6, que NO cambia lo decidido en el 0.7 (DEC-37, REQ-CORE-044):
 *  - `jobs` y `job_batches`: `horarios_app` SELECT, INSERT, UPDATE, DELETE; `horarios_platform` SELECT y DELETE.
 *  - `failed_jobs`: `horarios_app` solo INSERT; `horarios_platform` SELECT y DELETE.
 *  - `migrations`: ambos solo SELECT (lo que dejó el recorte de `2026_12_01_000001`).
 *  - Secuencias: `horarios_app` USAGE en `jobs_id_seq` y `failed_jobs_id_seq` (sin ella el INSERT falla); `horarios_platform`
 *    sin uso de ninguna («sin uso de la secuencia», §5.6); nadie sobre `migrations_id_seq`. Esto retira el `SELECT` sobre
 *    secuencias que los valores por defecto dejaron a la plataforma (y a la aplicación en `migrations_id_seq`): un
 *    `SELECT` de secuencia solo permite leer `last_value`, que ninguno necesita.
 * Idempotente: REVOKE ALL y GRANT del estado final. Si falta un rol la migración FALLA (un aviso la dejaría registrada
 * sin haber fijado nada). `horarios_resolver` no recibe nada aquí: no tiene ningún privilegio fuera de `organizations`.
 * Las tablas del framework no llevan RLS (ADR-002 §7.5); expand/contract: solo concede y recorta a roles que ninguna
 * versión anterior usa de otra forma.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'horarios_app') THEN
                    RAISE EXCEPTION 'El rol horarios_app no existe: ejecuta infra/postgres/init-roles.sh como superusuario antes de migrar (SYSADMIN.md §5).';
                END IF;
                IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'horarios_platform') THEN
                    RAISE EXCEPTION 'El rol horarios_platform no existe: ejecuta infra/postgres/init-roles.sh como superusuario antes de migrar (SYSADMIN.md §5).';
                END IF;
            END
            $$;

            REVOKE ALL ON jobs, job_batches, failed_jobs, migrations FROM horarios_app, horarios_platform;
            GRANT SELECT, INSERT, UPDATE, DELETE ON jobs, job_batches TO horarios_app;
            GRANT INSERT ON failed_jobs TO horarios_app;
            GRANT SELECT ON migrations TO horarios_app, horarios_platform;
            GRANT SELECT, DELETE ON jobs, job_batches, failed_jobs TO horarios_platform;

            REVOKE ALL ON SEQUENCE jobs_id_seq, failed_jobs_id_seq, migrations_id_seq FROM horarios_app, horarios_platform;
            GRANT USAGE ON SEQUENCE jobs_id_seq, failed_jobs_id_seq TO horarios_app;
            SQL);
    }

    public function down(): void
    {
        // Devuelve las tablas a lo mismo (no hay nada que restituir: el estado final de las tablas ya era el del 0.7) y
        // el SELECT de secuencias que dejaban los valores por defecto. Las concesiones de tabla se mantienen a propósito:
        // retirarlas dejaría la cola sin permisos con el script de roles ya sin valores por defecto.
        DB::unprepared(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'horarios_app') THEN
                    RAISE EXCEPTION 'El rol horarios_app no existe: ejecuta infra/postgres/init-roles.sh como superusuario antes de migrar (SYSADMIN.md §5).';
                END IF;
                IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'horarios_platform') THEN
                    RAISE EXCEPTION 'El rol horarios_platform no existe: ejecuta infra/postgres/init-roles.sh como superusuario antes de migrar (SYSADMIN.md §5).';
                END IF;
            END
            $$;

            GRANT SELECT ON SEQUENCE jobs_id_seq, failed_jobs_id_seq, migrations_id_seq TO horarios_platform;
            GRANT SELECT ON SEQUENCE migrations_id_seq TO horarios_app;
            SQL);
    }
};
