<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Recorte de `horarios_platform` en las tablas de colas (ADR-002 §7.5, DEC-37, REQ-CORE-044; decisión del usuario,
 * issue #56): solo `SELECT` y `DELETE` en `jobs`, `failed_jobs` y `job_batches`.
 *
 * El script de roles le concede por defecto `SELECT, INSERT, UPDATE, DELETE` en toda tabla nueva; aquí se retiran
 * `INSERT` y `UPDATE`. Lo que necesita la plataforma sigue funcionando:
 *  - `queue:prune-failed`, `queue:prune-batches`, `queue:flush`, `queue:forget` y `organizations:purge-queue`: SELECT y DELETE.
 *  - `queue:failed`: SELECT.
 *  - `queue:retry`: lee y borra el fallo con la conexión de plataforma y vuelve a encolar con la conexión por defecto
 *    (`horarios_app`), que sí tiene INSERT en `jobs` (un test lo ejecuta con los roles reales).
 * También se retira `USAGE` y `UPDATE` de las secuencias `jobs_id_seq` y `failed_jobs_id_seq` (sin INSERT no las
 * necesita); `SELECT` se conserva. `job_batches` usa clave de texto: sin secuencia.
 *
 * Expand/contract: solo retira privilegios a un rol que ninguna versión anterior del código usa para escribir en colas;
 * `down()` los devuelve (estado por defecto del script de roles). Si falta el rol, FALLA (init-roles.sh).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'horarios_platform') THEN
                    RAISE EXCEPTION 'El rol horarios_platform no existe: ejecuta infra/postgres/init-roles.sh como superusuario antes de migrar (SYSADMIN.md §5).';
                END IF;
                REVOKE INSERT, UPDATE ON jobs, failed_jobs, job_batches FROM horarios_platform;
                REVOKE USAGE, UPDATE ON SEQUENCE jobs_id_seq, failed_jobs_id_seq FROM horarios_platform;
            END
            $$
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'horarios_platform') THEN
                    RAISE EXCEPTION 'El rol horarios_platform no existe: ejecuta infra/postgres/init-roles.sh como superusuario antes de migrar (SYSADMIN.md §5).';
                END IF;
                GRANT INSERT, UPDATE ON jobs, failed_jobs, job_batches TO horarios_platform;
                GRANT USAGE ON SEQUENCE jobs_id_seq, failed_jobs_id_seq TO horarios_platform;
            END
            $$
            SQL);
    }
};
