<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Propietario lógico: CORE (paso 0.9, entrega 3). Rastro de plataforma `platform_audit_logs` (spec 0.9 §6.2; DEC-111,
 * 115, 116 y 119; ADR-004 §10 y §11; REQ-CORE-093, 057).
 *
 * - Tabla COMPARTIDA (sin `organization_id`, categoría `plataforma` del registro de `config/organizations.php`): la
 *   organización afectada va en `affected_organization_id`, SIN clave foránea (el rastro sobrevive a la purga de la
 *   organización, como DEC-63 en `audit_logs`) y sin RLS (la lee solo el backoffice del 1.6). No hay disparador de
 *   organización archivada: las operaciones de plataforma sobre una archivada también se auditan (DEC-119).
 * - Solo anexar: `horarios_platform` tiene `INSERT` POR COLUMNA, sin `id` ni `created_at` (DEC-116); `horarios_app` y
 *   `horarios_resolver`, nada. Ningún rol de la aplicación tiene `SELECT`, `UPDATE`, `DELETE` ni `TRUNCATE`. `id` es
 *   `GENERATED ALWAYS`: una identidad no exige `USAGE` de su secuencia para insertar.
 * - `created_at` lo fija el disparador `BEFORE INSERT` con la función `app.set_audit_created_at()` de la migración
 *   anterior (no se crea otra): es el instante de registro que fija la base de datos.
 *
 * Expand puro: tabla nueva; la versión anterior del código no la conoce. Reversión: `down()`, que se niega si la tabla
 * tiene datos almacenados.
 */
return new class extends Migration
{
    private const INSERT_COLUMNS = 'occurred_at, actor_type, actor_os_user, actor_host, event, affected_organization_id, context, request_id';

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE platform_audit_logs (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                occurred_at timestamptz NOT NULL,
                actor_type text NOT NULL,
                actor_os_user text NULL,
                actor_host text NULL,
                event text NOT NULL,
                affected_organization_id bigint NULL,
                context jsonb NULL,
                request_id text NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT platform_audit_logs_actor_type_check CHECK (actor_type IN ('consola', 'sistema')),
                CONSTRAINT platform_audit_logs_event_format_check CHECK (event ~ '^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$'),
                CONSTRAINT platform_audit_logs_request_id_format_check CHECK (request_id IS NULL OR request_id ~ '^[0-7][0-9a-hjkmnp-tv-z]{25}$'),
                CONSTRAINT platform_audit_logs_context_object_check CHECK (context IS NULL OR jsonb_typeof(context) = 'object')
            );

            CREATE INDEX platform_audit_logs_org_occurred_index ON platform_audit_logs (affected_organization_id, occurred_at);
            CREATE INDEX platform_audit_logs_occurred_index ON platform_audit_logs (occurred_at);

            CREATE TRIGGER set_audit_created_at BEFORE INSERT ON platform_audit_logs
                FOR EACH ROW EXECUTE FUNCTION app.set_audit_created_at();

            REVOKE ALL ON TABLE platform_audit_logs FROM PUBLIC, horarios_app, horarios_platform, horarios_resolver;
            SQL);

        DB::statement('GRANT INSERT ('.self::INSERT_COLUMNS.') ON TABLE platform_audit_logs TO horarios_platform');
    }

    public function down(): void
    {
        OrganizationSchema::dropIfWithoutStorage('platform_audit_logs');
    }
};
