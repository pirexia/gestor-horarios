<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Propietario lógico: CORE (paso 0.8, DEC-65). Tabla `branches` (spec 0.8 §5.1; ADR-003; REQ-CORE-067 a 071).
 * El 1.1 la traslada a su módulo con el mismo nombre de fichero.
 *
 * - Código único por organización solo entre los no dados de baja (índice parcial, DEC-90).
 * - Código inmutable (DEC-73): `horarios_app` tiene `UPDATE` por columna, sin `code` ni, como en toda tabla del núcleo,
 *   `id`, `public_id`, `organization_id` o `created_at`.
 * - Borrado lógico (DEC-57): sin `DELETE`.
 * - Ubicación (DEC-61): país alfa-2, región ISO 3166-2 del mismo país, municipio como texto libre no vacío.
 * - Zona horaria IANA (DEC-62): disparador no `SECURITY DEFINER`, porque un `CHECK` no puede consultar el catálogo.
 *   Exige un nombre de `pg_timezone_names` con forma `Área/Lugar` fuera de `Etc/`, `posix/` y `right/`, o `UTC`: así
 *   quedan fuera las copias del árbol de tzdata, las abreviaturas y los alias del sistema (`CET`, `GMT`, `localtime`, `posixrules`, `Factory`), esté como esté empaquetado
 *   tzdata. La barrera del servidor es `App\Support\Time\IanaTimezone`.
 *
 * Expand puro: tabla y función nuevas. Reversión: `down()`.
 * `OR REPLACE`: `migrate:fresh` borra las tablas de `public`, pero no las funciones del esquema `app`.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::create('branches', 'organizations', function (Blueprint $table) {
            $table->text('code');
            $table->text('name');
            $table->text('country_code');
            $table->text('region_code')->nullable();
            $table->text('municipality_code')->nullable();
            $table->text('timezone');
            $table->timestampTz('deleted_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        }, ['SELECT', 'INSERT']);

        DB::unprepared(<<<'SQL'
            ALTER TABLE branches
                ADD CONSTRAINT branches_country_code_format CHECK (country_code ~ '^[A-Z]{2}$'),
                ADD CONSTRAINT branches_region_code_format CHECK (region_code ~ '^[A-Z]{2}-[A-Z0-9]{1,3}$'),
                ADD CONSTRAINT branches_region_code_country CHECK (left(region_code, 2) = country_code),
                ADD CONSTRAINT branches_municipality_code_not_empty CHECK (municipality_code <> '');

            CREATE UNIQUE INDEX branches_organization_id_code_unique ON branches (organization_id, code) WHERE deleted_at IS NULL;

            GRANT UPDATE (name, country_code, region_code, municipality_code, timezone, deleted_at, updated_at)
                ON branches TO horarios_app;

            CREATE OR REPLACE FUNCTION app.enforce_branch_timezone() RETURNS trigger
                LANGUAGE plpgsql
                SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
                IF NEW.timezone <> 'UTC' AND (
                    NEW.timezone NOT LIKE '%/%'
                    OR NEW.timezone LIKE 'Etc/%'
                    OR NEW.timezone LIKE 'posix/%'
                    OR NEW.timezone LIKE 'right/%'
                    OR NOT EXISTS (SELECT 1 FROM pg_catalog.pg_timezone_names z WHERE z.name = NEW.timezone)
                ) THEN
                    RAISE EXCEPTION 'Zona horaria no válida: se exige un nombre IANA' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $$;

            CREATE TRIGGER enforce_branch_timezone BEFORE INSERT OR UPDATE OF timezone ON branches
                FOR EACH ROW EXECUTE FUNCTION app.enforce_branch_timezone();

            REVOKE EXECUTE ON FUNCTION app.enforce_branch_timezone() FROM PUBLIC;
            SQL);
    }

    public function down(): void
    {
        OrganizationSchema::drop('branches');
        DB::unprepared('DROP FUNCTION IF EXISTS app.enforce_branch_timezone()');
    }
};
