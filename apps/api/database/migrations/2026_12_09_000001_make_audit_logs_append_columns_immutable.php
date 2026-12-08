<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Propietario lógico: CORE (paso 0.9, entrega 1). Anexo inmutable de `audit_logs` y formato de sus columnas (spec 0.9
 * §6.1; DEC-94, 95, 101 y 116; ADR-004 §11; issue #91; REQ-CORE-057 y 086).
 *
 * - `CHECK` de formato de `event`, `auditable_type` y `request_id`, y de objeto en `changes` y `context`.
 * - `horarios_app` pasa de `INSERT` de tabla a `INSERT` por columna, sin `id` ni `created_at`, en el padre y en cada
 *   partición existente (las nuevas lo copian con `OrganizationSchema::partition()`, DEC-117).
 * - Disparador `BEFORE INSERT` en el padre (PostgreSQL lo clona en las particiones) que fija `created_at = now()` para
 *   cualquier rol, también `horarios_owner`.
 *
 * `CHECK` con `ADD CONSTRAINT` directo y no `NOT VALID`: `audit_logs` no tiene filas en ningún entorno con datos (nadie
 * escribía antes de este paso) y PostgreSQL limita `NOT VALID` en tablas particionadas.
 *
 * Compatible con la versión anterior (que no escribe en la tabla). Reversión: `down()`, que devuelve el `INSERT` de tabla.
 */
return new class extends Migration
{
    private const COLUMNS = 'organization_id, occurred_at, actor_type, actor_user_id, event, auditable_type, auditable_id, changes, context, request_id';

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE audit_logs
                ADD CONSTRAINT audit_logs_event_format_check CHECK (event ~ '^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$'),
                ADD CONSTRAINT audit_logs_auditable_type_format_check CHECK (auditable_type ~ '^[a-z][a-z0-9_]*$'),
                ADD CONSTRAINT audit_logs_request_id_format_check CHECK (request_id IS NULL OR request_id ~ '^[0-7][0-9a-hjkmnp-tv-z]{25}$'),
                ADD CONSTRAINT audit_logs_changes_object_check CHECK (changes IS NULL OR jsonb_typeof(changes) = 'object'),
                ADD CONSTRAINT audit_logs_context_object_check CHECK (context IS NULL OR jsonb_typeof(context) = 'object');

            CREATE OR REPLACE FUNCTION app.set_audit_created_at() RETURNS trigger
                LANGUAGE plpgsql
                SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
                NEW.created_at := pg_catalog.now();
                RETURN NEW;
            END
            $$;

            CREATE TRIGGER set_audit_created_at BEFORE INSERT ON audit_logs
                FOR EACH ROW EXECUTE FUNCTION app.set_audit_created_at();

            REVOKE EXECUTE ON FUNCTION app.set_audit_created_at() FROM PUBLIC;
            SQL);

        foreach ($this->tables() as $table) {
            // El `REVOKE` de tabla retira también cualquier privilegio de columna anterior.
            DB::statement("REVOKE INSERT ON TABLE {$table} FROM horarios_app");
            DB::statement('GRANT INSERT ('.self::COLUMNS.") ON TABLE {$table} TO horarios_app");
        }
    }

    public function down(): void
    {
        foreach ($this->tables() as $table) {
            DB::statement('REVOKE INSERT ('.self::COLUMNS.") ON TABLE {$table} FROM horarios_app");
            DB::statement("GRANT INSERT ON TABLE {$table} TO horarios_app");
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS set_audit_created_at ON audit_logs;
            DROP FUNCTION IF EXISTS app.set_audit_created_at();

            ALTER TABLE audit_logs
                DROP CONSTRAINT IF EXISTS audit_logs_event_format_check,
                DROP CONSTRAINT IF EXISTS audit_logs_auditable_type_format_check,
                DROP CONSTRAINT IF EXISTS audit_logs_request_id_format_check,
                DROP CONSTRAINT IF EXISTS audit_logs_changes_object_check,
                DROP CONSTRAINT IF EXISTS audit_logs_context_object_check;
            SQL);
    }

    /** @return list<string> el padre y sus particiones existentes, ya entrecomillados */
    private function tables(): array
    {
        $partitions = DB::select("select quote_ident(c.relname) as name from pg_inherits i join pg_class c on c.oid = i.inhrelid where i.inhparent = 'audit_logs'::regclass order by 1");

        return ['audit_logs', ...array_map(static fn (object $row): string => (string) $row->name, $partitions)];
    }
};
