<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Propietario lógico: PERM (paso 0.8, DEC-65). Tabla `role_permissions` (spec 0.8 §5.1; DEC-64 y 79; REQ-PERM-002 y 003).
 * El 1.5 la traslada a su módulo con el mismo nombre de fichero.
 *
 * - Rol × permiso × ámbito, sin columna de efecto: no hay denegaciones (DEC-64). Que el ámbito esté en
 *   `permissions.applicable_scopes` lo valida el servidor (`App\Support\Permissions\PermissionScopes`, INV-010).
 * - FK compuesta a `roles` (la unicidad hace de índice hijo) y simple al catálogo `permissions`. Sin `public_id`.
 * - Disparador DEC-79: solo `horarios_owner` toca las concesiones de un rol de sistema. En un `UPDATE` comprueba el rol
 *   de la fila vieja y el de la nueva, para que no se mueva una concesión hacia o desde un rol de sistema.
 *   - La consulta del rol va con los permisos y la RLS de quien dispara (sin `SECURITY DEFINER`). Si el rol no es
 *     visible, se rechaza: entre la consulta y la comprobación de la FK podría confirmarse un rol de sistema nuevo.
 *   - `FOR SHARE` bloquea la fila del rol hasta el final de la transacción: un cambio concurrente de `system_key` no se
 *     cuela entre la comprobación y la confirmación (`horarios_app` puede pedirlo: tiene `UPDATE` de columnas en `roles`).
 *   - Consecuencia de ese `FOR SHARE`: dos transacciones que escriben concesiones del mismo rol y DESPUÉS actualizan su
 *     fila en `roles` se interbloquean (`40P01`; PostgreSQL aborta una). Regla para quien edite un rol: bloquear primero
 *     su fila (`lockForUpdate()`) y escribir las concesiones después.
 *   - Salta antes el disparador de organización archivada (orden alfabético).
 * - `UPDATE` por columna: nunca `id`, `organization_id` ni `created_at`.
 *
 * Expand puro: tabla y función nuevas. Reversión: `down()`.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::create('role_permissions', 'organizations', function (Blueprint $table) {
            OrganizationSchema::foreign($table, 'role_id', 'roles', withIndex: false);
            $table->foreignId('permission_id')->constrained('permissions');
            $table->text('scope');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['organization_id', 'role_id', 'permission_id']);
        }, ['SELECT', 'INSERT', 'DELETE']);

        DB::unprepared(<<<'SQL'
            ALTER TABLE role_permissions
                ADD CONSTRAINT role_permissions_scope_check CHECK (scope IN ('organizacion', 'branch', 'equipo', 'propio'));

            GRANT UPDATE (role_id, permission_id, scope, updated_at) ON role_permissions TO horarios_app;

            CREATE OR REPLACE FUNCTION app.reject_system_role_permission_writes() RETURNS trigger
                LANGUAGE plpgsql
                SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
                organizations bigint[] := '{}';
                roles bigint[] := '{}';
                role_system_key text;
            BEGIN
                IF current_user <> 'horarios_owner' THEN
                    IF TG_OP <> 'INSERT' THEN
                        organizations := organizations || OLD.organization_id;
                        roles := roles || OLD.role_id;
                    END IF;
                    IF TG_OP <> 'DELETE' THEN
                        organizations := organizations || NEW.organization_id;
                        roles := roles || NEW.role_id;
                    END IF;

                    FOR i IN 1 .. cardinality(roles) LOOP
                        SELECT r.system_key INTO role_system_key FROM public.roles r
                            WHERE r.organization_id = organizations[i] AND r.id = roles[i]
                            FOR SHARE;
                        IF NOT FOUND OR role_system_key IS NOT NULL THEN
                            RAISE EXCEPTION 'Las concesiones de un rol de sistema o no visible no se pueden escribir'
                                USING ERRCODE = 'integrity_constraint_violation';
                        END IF;
                    END LOOP;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;
                RETURN NEW;
            END
            $$;

            CREATE TRIGGER reject_system_role_permission_writes BEFORE INSERT OR UPDATE OR DELETE ON role_permissions
                FOR EACH ROW EXECUTE FUNCTION app.reject_system_role_permission_writes();

            REVOKE EXECUTE ON FUNCTION app.reject_system_role_permission_writes() FROM PUBLIC;
            SQL);
    }

    public function down(): void
    {
        OrganizationSchema::drop('role_permissions');
        DB::unprepared('DROP FUNCTION IF EXISTS app.reject_system_role_permission_writes();');
    }
};
