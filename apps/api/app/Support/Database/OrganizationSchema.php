<?php

declare(strict_types=1);

namespace App\Support\Database;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Ayudante de migración de tablas de organización (ADR-002 §3-§5, REQ-CORE-035).
 *
 * Una tabla de organización se crea SIEMPRE con este ayudante, en un solo sitio y sin pasos manuales:
 * `id`, `organization_id NOT NULL DEFAULT app.current_organization_id()` con clave foránea a la tabla raíz
 * `ON DELETE RESTRICT` (DEC-25), `UNIQUE (organization_id, id)`, y la política `organization_isolation` con `ENABLE` + `FORCE` y el mismo predicado en `USING` y `WITH CHECK`.
 * Se ejecuta con la conexión de `horarios_owner` (`migrate --database=pgsql_owner`).
 *
 * Prohibido, en cualquier variante: un predicado que conceda filas sin contexto (`OR … IS NULL`).
 * El test de catálogo compara el predicado literal.
 */
final class OrganizationSchema
{
    public const POLICY = 'organization_isolation';

    /** Predicado exacto de ADR-002 §3. */
    public const PREDICATE = 'organization_id = app.current_organization_id()';

    /** Predicado de la raíz (`organizations`, ADR-002 §3): su propia fila es la organización en curso. */
    public const ROOT_PREDICATE = 'id = app.current_organization_id()';

    /**
     * Crea una tabla de organización. `$rootTable` es la tabla raíz de organizaciones (en el 0.8, `organizations`; en la
     * sonda del 0.7, `probe_organizations`): `organization_id` la referencia con `ON DELETE RESTRICT` (DEC-25), de modo
     * que un contexto inexistente no puede escribir filas huérfanas y una organización con datos no se borra por
     * accidente. La raíz debe crearse antes (orden de migraciones). El callback añade el resto de columnas, índices y
     * claves foráneas (estas últimas con {@see self::foreign()}).
     *
     * @param  Closure(Blueprint): void  $columns
     */
    public static function create(string $table, string $rootTable, Closure $columns): void
    {
        DB::connection()->getSchemaBuilder()->create($table, static function (Blueprint $blueprint) use ($rootTable, $columns): void {
            $blueprint->id();
            $blueprint->unsignedBigInteger('organization_id')
                ->default(DB::raw('app.current_organization_id()'));
            $blueprint->unique(['organization_id', 'id']);
            $blueprint->foreign('organization_id')->references('id')->on($rootTable)->restrictOnDelete();

            $columns($blueprint);
        });

        self::enableRls($table);
    }

    /**
     * Crea la tabla raíz de organizaciones (sin `organization_id`: la fila ES la organización), con RLS forzada y la
     * política propia de ADR-002 §3 (`USING (id = app.current_organization_id())`). El alta y el listado van por
     * `horarios_platform`. Es una tabla compartida del registro de `config/organizations.php`.
     *
     * @param  Closure(Blueprint): void  $columns
     */
    public static function createRoot(string $table, Closure $columns): void
    {
        DB::connection()->getSchemaBuilder()->create($table, static function (Blueprint $blueprint) use ($columns): void {
            $blueprint->id();
            $columns($blueprint);
        });

        self::enableRls($table, self::ROOT_PREDICATE);
    }

    /**
     * Clave foránea compuesta `(organization_id, <columna>) → <padre> (organization_id, id)` (ADR-002 §4):
     * una FK simple permitiría apuntar a una fila de otra organización, porque RLS no protege la integridad
     * referencial. Crea también el índice del lado hijo `(organization_id, <columna>)` que PostgreSQL no crea solo
     * (sin él, borrar o actualizar el padre recorre toda la tabla hija); `$withIndex = false` lo omite cuando la
     * tabla ya tiene otro índice que empieza por esas dos columnas (el test de catálogo lo exige igualmente).
     */
    public static function foreign(Blueprint $blueprint, string $column, string $parentTable, bool $withIndex = true): void
    {
        $blueprint->unsignedBigInteger($column);
        $blueprint->foreign(['organization_id', $column])
            ->references(['organization_id', 'id'])
            ->on($parentTable);

        if ($withIndex) {
            $blueprint->index(['organization_id', $column]);
        }
    }

    /**
     * Habilita y fuerza RLS con la política única de organización. También para cada partición de una tabla
     * de organización: una partición no hereda la política para el acceso directo (ADR-002 §3).
     */
    public static function enableRls(string $table, string $predicate = self::PREDICATE): void
    {
        $connection = DB::connection();
        $connection->getSchemaBuilder(); // inicializa la gramática de esquema si aún no lo está
        $wrapped = $connection->getSchemaGrammar()->wrapTable($table);
        $policy = self::POLICY;

        DB::statement("ALTER TABLE {$wrapped} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$wrapped} FORCE ROW LEVEL SECURITY");
        DB::statement(
            "CREATE POLICY {$policy} ON {$wrapped} USING ({$predicate}) WITH CHECK ({$predicate})",
        );
    }

    public static function drop(string $table): void
    {
        DB::connection()->getSchemaBuilder()->dropIfExists($table);
    }
}
