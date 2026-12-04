<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Privilegios recortados de las tablas del framework (ADR-002 §2 y §7.5, REQ-CORE-007 y 044).
 *
 * El script de roles concede por defecto SELECT, INSERT, UPDATE y DELETE sobre toda tabla nueva del propietario;
 * lo que se recorta tabla a tabla se hace aquí, porque las tablas no existen cuando corre el script:
 *  - `migrations`: ni horarios_app ni horarios_platform escriben (solo horarios_owner migra).
 *  - `failed_jobs`: horarios_app solo INSERT (el worker registra el fallo; leer, reintentar y podar es de
 *    horarios_platform, que conserva el DML para la poda).
 * `jobs` y `job_batches` quedan con el DML por defecto hasta el tramo de colas del paso 0.7.
 * Tablas y secuencias en la misma migración (un REVOKE incluye la secuencia, PE ADR-047 §4.4).
 * Si falta un rol la migración FALLA (no basta un aviso: quedaría registrada sin haber recortado nada). Después, la
 * migración 2026_12_04_000001 recorta a `horarios_platform` a SELECT y DELETE en las tablas de colas.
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
                IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'horarios_app') THEN
                    REVOKE INSERT, UPDATE, DELETE ON migrations FROM horarios_app;
                    REVOKE USAGE, UPDATE ON SEQUENCE migrations_id_seq FROM horarios_app;
                    REVOKE ALL ON failed_jobs FROM horarios_app;
                    GRANT INSERT ON failed_jobs TO horarios_app;
                END IF;
                IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'horarios_platform') THEN
                    REVOKE INSERT, UPDATE, DELETE ON migrations FROM horarios_platform;
                    REVOKE USAGE, UPDATE ON SEQUENCE migrations_id_seq FROM horarios_platform;
                END IF;
            END
            $$
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'horarios_app') THEN
                    GRANT INSERT, UPDATE, DELETE ON migrations TO horarios_app;
                    GRANT USAGE ON SEQUENCE migrations_id_seq TO horarios_app;
                    GRANT SELECT, UPDATE, DELETE ON failed_jobs TO horarios_app;
                END IF;
                IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'horarios_platform') THEN
                    GRANT INSERT, UPDATE, DELETE ON migrations TO horarios_platform;
                    GRANT USAGE ON SEQUENCE migrations_id_seq TO horarios_platform;
                END IF;
            END
            $$
            SQL);
    }
};
