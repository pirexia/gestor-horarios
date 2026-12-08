<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Propietario lógico: CORE (paso 0.8, DEC-65). Raíz `organizations` (spec 0.8 §5.1 y §5.5; ADR-003 §1, §7 y §10;
 * REQ-CORE-060, 061, 064 y 074). El 1.1 la traslada a su módulo con el mismo nombre de fichero.
 *
 * - RLS forzada con `id = app.current_organization_id()`: `horarios_app` solo ve su fila.
 * - Privilegios explícitos y por columna (DEC-59, DEC-75, DEC-76): `horarios_app` lee y actualiza `name`,
 *   `default_locale` y `updated_at`; `horarios_platform` solo `SELECT (id, status)`; `horarios_resolver` solo
 *   `SELECT (id, public_id)`. Nadie inserta ni borra (el alta y los cambios de estado llegan con el 1.6) ni usa la
 *   secuencia.
 * - Disparador de transiciones de estado (DEC-77, DEC-85), para todo rol.
 * - Función de disparador de solo lectura de las organizaciones `archivada` (DEC-77, DEC-89), que
 *   `OrganizationSchema` pone en cada tabla de organización que referencia esta raíz; por eso se crea aquí, antes que
 *   cualquiera de ellas.
 * Carrera al archivar: bajo READ COMMITTED, una escritura podía leer `activa` mientras otra transacción archivaba sin
 * confirmar. Las dos funciones se serializan con un bloqueo consultivo de transacción por organización (misma clave):
 * compartido quien escribe, exclusivo quien cambia el estado. No se usa `FOR SHARE`, que exigiría `UPDATE` sobre la raíz.
 * Las dos funciones son de `horarios_owner`, en el esquema `app`, sin `SECURITY DEFINER` y con `search_path` fijo.
 * `OR REPLACE`: `migrate:fresh` borra las tablas de `public`, pero no las funciones del esquema `app`.
 * Una función de disparador no necesita `EXECUTE` del rol que dispara (DEC-88).
 *
 * Expand puro: tabla y funciones nuevas. Reversión: `down()`, con las tablas dependientes ya revertidas.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::createRoot('organizations', function (Blueprint $table) {
            $table->text('name');
            $table->text('status')->default('activa');
            $table->text('default_locale')->default('es-ES');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE organizations
                ADD CONSTRAINT organizations_status_check CHECK (status IN ('activa', 'suspendida', 'archivada', 'en_purga')),
                ADD CONSTRAINT organizations_default_locale_format CHECK (default_locale ~ '^[a-z]{2,3}(-[A-Z]{2})?$');

            GRANT SELECT ON organizations TO horarios_app;
            GRANT UPDATE (name, default_locale, updated_at) ON organizations TO horarios_app;
            GRANT SELECT (id, status) ON organizations TO horarios_platform;
            GRANT SELECT (id, public_id) ON organizations TO horarios_resolver;

            CREATE OR REPLACE FUNCTION app.enforce_organization_status_transition() RETURNS trigger
                LANGUAGE plpgsql
                SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
                -- Espera a las escrituras en curso de la organización y detiene las nuevas hasta confirmar.
                PERFORM pg_advisory_xact_lock(hashtextextended('organizations:' || NEW.id, 0));

                IF (OLD.status, NEW.status) NOT IN (
                    ('activa', 'suspendida'), ('suspendida', 'activa'),
                    ('activa', 'archivada'), ('suspendida', 'archivada'),
                    ('archivada', 'activa'), ('archivada', 'en_purga')
                ) THEN
                    RAISE EXCEPTION 'Transición de estado de organización no permitida: % -> %', OLD.status, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $$;

            CREATE TRIGGER enforce_organization_status_transition BEFORE UPDATE OF status ON organizations
                FOR EACH ROW WHEN (OLD.status IS DISTINCT FROM NEW.status)
                EXECUTE FUNCTION app.enforce_organization_status_transition();

            CREATE OR REPLACE FUNCTION app.reject_archived_organization_writes() RETURNS trigger
                LANGUAGE plpgsql
                SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
                affected bigint[];
                organization bigint;
                current_status text;
            BEGIN
                -- DEC-89: las migraciones (rellenos expand/contract) escriben también en las archivadas.
                IF current_user <> 'horarios_owner' THEN
                    IF TG_OP = 'INSERT' THEN
                        affected := ARRAY[NEW.organization_id];
                    ELSIF TG_OP = 'DELETE' THEN
                        affected := ARRAY[OLD.organization_id];
                    ELSE
                        affected := ARRAY[OLD.organization_id, NEW.organization_id];
                    END IF;

                    FOREACH organization IN ARRAY affected LOOP
                        -- Compartido y reentrante (OLD y NEW suelen ser la misma): tras esperar, el SELECT ve el estado confirmado.
                        PERFORM pg_advisory_xact_lock_shared(hashtextextended('organizations:' || organization, 0));
                        SELECT o.status INTO current_status FROM public.organizations o WHERE o.id = organization;
                        -- Raíz no visible para quien escribe: se rechaza (la RLS tampoco lo permitiría).
                        IF NOT FOUND THEN
                            RAISE EXCEPTION 'La organización de la fila no es visible para esta sesión'
                                USING ERRCODE = 'insufficient_privilege';
                        END IF;
                        IF current_status = 'archivada' THEN
                            RAISE EXCEPTION 'Organización archivada: sus datos son de solo lectura'
                                USING ERRCODE = 'object_not_in_prerequisite_state';
                        END IF;
                    END LOOP;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;
                RETURN NEW;
            END
            $$;

            REVOKE EXECUTE ON FUNCTION app.enforce_organization_status_transition() FROM PUBLIC;
            REVOKE EXECUTE ON FUNCTION app.reject_archived_organization_writes() FROM PUBLIC;
            SQL);
    }

    public function down(): void
    {
        OrganizationSchema::drop('organizations');
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS app.enforce_organization_status_transition();
            DROP FUNCTION IF EXISTS app.reject_archived_organization_writes();
            SQL);
    }
};
