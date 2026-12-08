<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Propietario lógico: PERM (paso 0.8, DEC-65). Tabla `roles` (spec 0.8 §5.1; DEC-57, 72, 79, 84 y 90; REQ-PERM-002,
 * REQ-CORE-071). El 1.5 la traslada a su módulo con el mismo nombre de fichero.
 *
 * - Un rol es de sistema (`system_key` + `name_key`) o propio (`name`), nunca ambas cosas ni ninguna.
 * - `system_key` referencia las plantillas globales (FK simple a catálogo); una copia por organización y no se da de baja.
 * - Nombre único entre los roles vigentes (índice parcial, DEC-90): los de sistema llevan `name` nulo y no colisionan.
 * - Disparador de roles de sistema (DEC-79): solo `horarios_owner` los crea, cambia o borra. Rechaza la fila vieja y la
 *   nueva, así que tampoco se convierte un rol propio en uno de sistema. Función de `horarios_owner`, en `app`, sin
 *   `SECURITY DEFINER`, con `search_path` fijo y sin `EXECUTE` para nadie (DEC-88). Código `23000`, que no usa ninguna
 *   otra barrera de estas tablas: se distingue del `42501` de privilegios y del `23514` de los `CHECK`.
 * - Sin `DELETE` (borrado lógico, INV-004). `UPDATE` por columna: nunca `id`, `public_id`, `organization_id` ni
 *   `created_at`.
 *
 * Expand puro: tabla y función nuevas. `OR REPLACE`: `migrate:fresh` no borra las funciones del esquema `app`.
 * Reversión: `down()`, con `role_permissions` y `role_assignments` ya revertidas.
 */
return new class extends Migration
{
    private const SYSTEM_KEYS = [
        'admin_organizacion', 'rrhh', 'admin_branch', 'gestor_equipo',
        'coordinador_guardias', 'empleado', 'auditor_dpo', 'visualizador',
    ];

    public function up(): void
    {
        OrganizationSchema::create('roles', 'organizations', function (Blueprint $table) {
            $table->text('system_key')->nullable();
            $table->text('name_key')->nullable();
            $table->text('name')->nullable();
            $table->timestampTz('deleted_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('system_key')->references('system_key')->on('role_templates');
            $table->unique(['organization_id', 'system_key']);
        });

        $keys = "'".implode("', '", self::SYSTEM_KEYS)."'";
        DB::unprepared(<<<SQL
            ALTER TABLE roles
                ADD CONSTRAINT roles_system_key_check CHECK (system_key IN ({$keys})),
                ADD CONSTRAINT roles_system_or_custom_check CHECK (
                    (system_key IS NOT NULL AND name_key IS NOT NULL AND name IS NULL)
                    OR (system_key IS NULL AND name_key IS NULL AND name IS NOT NULL)
                ),
                ADD CONSTRAINT roles_system_not_deleted_check CHECK (system_key IS NULL OR deleted_at IS NULL);

            CREATE UNIQUE INDEX roles_organization_id_name_unique ON roles (organization_id, name) WHERE deleted_at IS NULL;

            GRANT UPDATE (system_key, name_key, name, deleted_at, updated_at) ON roles TO horarios_app;
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION app.reject_system_role_writes() RETURNS trigger
                LANGUAGE plpgsql
                SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
                is_system boolean := false;
            BEGIN
                IF current_user <> 'horarios_owner' THEN
                    IF TG_OP <> 'INSERT' THEN
                        is_system := OLD.system_key IS NOT NULL;
                    END IF;
                    IF TG_OP <> 'DELETE' THEN
                        is_system := is_system OR NEW.system_key IS NOT NULL;
                    END IF;
                    IF is_system THEN
                        RAISE EXCEPTION 'Los roles de sistema no se crean, editan ni borran: se clonan'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;
                RETURN NEW;
            END
            $$;

            CREATE TRIGGER reject_system_role_writes BEFORE INSERT OR UPDATE OR DELETE ON roles
                FOR EACH ROW EXECUTE FUNCTION app.reject_system_role_writes();

            REVOKE EXECUTE ON FUNCTION app.reject_system_role_writes() FROM PUBLIC;
            SQL);
    }

    public function down(): void
    {
        OrganizationSchema::drop('roles');
        DB::unprepared('DROP FUNCTION IF EXISTS app.reject_system_role_writes();');
    }
};
