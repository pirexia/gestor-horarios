<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Privilegios explícitos de las tablas de colas (ADR-002 §7.5, DEC-37, REQ-CORE-044), sin tocar la migración
 * `restrict_framework_table_privileges` ya mezclada. Hasta aquí `jobs` y `job_batches` dependían de los privilegios por
 * defecto del script de roles; ahora no:
 *  - `horarios_app` (API y worker): `SELECT, INSERT, UPDATE, DELETE` en `jobs` y `job_batches` (la API encola; el worker
 *    reserva, borra y actualiza los contadores del lote), nunca `TRUNCATE`; uso de la secuencia de `jobs` y de
 *    `failed_jobs` (el INSERT de ésta es el único privilegio que tiene sobre ella).
 *  - `horarios_platform`: `SELECT` y `DELETE` en las tres (poda, purga por organización, `queue:failed` y `queue:retry`,
 *    DEC-37). Se CONCEDEN; no se retira nada de lo que ya tenía. En concreto se CONSERVA su `INSERT` por defecto en
 *    `jobs`: `queue:retry` vuelve a encolar el trabajo fallido y puede correr con la cola apuntando a la plataforma
 *    (DEC-37); recortarlo sería una decisión nueva (test de REQ-CORE-044).
 * Las tablas del framework no llevan RLS (ADR-002 §7.5): lo que las separa por organización es el contrato de jobs.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'horarios_app') THEN
                    REVOKE ALL ON jobs, job_batches FROM horarios_app;
                    GRANT SELECT, INSERT, UPDATE, DELETE ON jobs, job_batches TO horarios_app;
                    REVOKE ALL ON SEQUENCE jobs_id_seq, failed_jobs_id_seq FROM horarios_app;
                    GRANT USAGE ON SEQUENCE jobs_id_seq, failed_jobs_id_seq TO horarios_app;
                ELSE
                    RAISE NOTICE 'El rol horarios_app no existe: no se fijan sus privilegios de colas (aplicar infra/postgres/init-roles.sh y repetir la migración).';
                END IF;
                IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'horarios_platform') THEN
                    GRANT SELECT, DELETE ON jobs, job_batches, failed_jobs TO horarios_platform;
                ELSE
                    RAISE NOTICE 'El rol horarios_platform no existe: no se fijan sus privilegios de colas (aplicar infra/postgres/init-roles.sh y repetir la migración).';
                END IF;
            END
            $$
            SQL);
    }

    public function down(): void
    {
        // Vuelve a los privilegios por defecto del script de roles (DML en jobs y job_batches; USAGE y SELECT en secuencias).
        DB::unprepared(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'horarios_app') THEN
                    GRANT USAGE, SELECT ON SEQUENCE jobs_id_seq, failed_jobs_id_seq TO horarios_app;
                END IF;
            END
            $$
            SQL);
    }
};
