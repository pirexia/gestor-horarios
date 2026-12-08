<?php

declare(strict_types=1);

namespace App\Support\Database;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Ayudante de migración de tablas de organización (ADR-002 §3-§5, REQ-CORE-035; ADR-003 §4, §5, §7 y §12).
 *
 * Una tabla de organización se crea SIEMPRE con este ayudante, en un solo sitio y sin pasos manuales:
 * `id`, `organization_id NOT NULL DEFAULT app.current_organization_id()` con clave foránea a la tabla raíz
 * `ON DELETE RESTRICT` (DEC-25), `UNIQUE (organization_id, id)`, `public_id` ULID en minúsculas (DEC-54, salvo la lista
 * cerrada {@see self::TABLES_WITHOUT_PUBLIC_ID}), la política `organization_isolation` con `ENABLE` + `FORCE` y el mismo
 * predicado en `USING` y `WITH CHECK`, y los privilegios EXPLÍCITOS de `horarios_app` (DEC-82 y DEC-86: el script de roles
 * ya no concede nada por defecto), y el disparador de organización `archivada` si la raíz es `organizations` (DEC-77). Se ejecuta con la conexión de `horarios_owner` (`migrate --database=pgsql_owner`).
 *
 * Prohibido, en cualquier variante: un predicado que conceda filas sin contexto (`OR … IS NULL`).
 * El test de catálogo compara el predicado literal.
 */
final class OrganizationSchema
{
    public const POLICY = 'organization_isolation';

    /** Tabla raíz real de organizaciones (spec 0.8 §5.1). La sonda de los tests usa la suya, sin disparador de archivada. */
    public const ROOT_TABLE = 'organizations';

    /** Función de disparador de solo lectura de una organización `archivada` (DEC-77, DEC-89); la crea la migración de la raíz. */
    public const ARCHIVED_FUNCTION = 'app.reject_archived_organization_writes';

    /** Nombre del disparador que {@see self::protectArchived()} pone en cada tabla. */
    public const ARCHIVED_TRIGGER = 'reject_archived_organization_writes';

    /** Predicado exacto de ADR-002 §3. */
    public const PREDICATE = 'organization_id = app.current_organization_id()';

    /** Predicado de la raíz (`organizations`, ADR-002 §3): su propia fila es la organización en curso. */
    public const ROOT_PREDICATE = 'id = app.current_organization_id()';

    /**
     * Tablas de organización que NO se exponen por identificador y por eso no llevan `public_id` (DEC-54 y DEC-81): lista
     * cerrada, que vigila el test de catálogo (REQ-CORE-063). Ampliarla exige una decisión.
     */
    public const TABLES_WITHOUT_PUBLIC_ID = ['role_permissions', 'module_subscriptions', 'audit_logs'];

    /** Formato del `public_id` (DEC-54): ULID de 26 caracteres en MINÚSCULAS (alfabeto de Crockford). */
    public const PUBLIC_ID_PATTERN = '^[0-7][0-9a-hjkmnp-tv-z]{25}$';

    /** Rol que concede el ayudante (DEC-86): el único que accede a las tablas de organización. */
    public const APP_ROLE = 'horarios_app';

    /**
     * Privilegios de tabla que el ayudante puede conceder a `horarios_app`. Nunca `TRUNCATE` (se salta RLS), `REFERENCES`
     * ni `TRIGGER`; cada migración ajusta el conjunto a lo de la especificación.
     */
    public const GRANTABLE_PRIVILEGES = ['SELECT', 'INSERT', 'UPDATE', 'DELETE'];

    /**
     * Conjunto habitual de {@see self::create()}: sin `DELETE` (borrado lógico, INV-004) y sin `UPDATE` de tabla (issue #85):
     * cada migración concede `UPDATE` POR COLUMNA, todas menos `id`, `public_id`, `organization_id` y `created_at` (spec 0.8 §5).
     */
    public const DEFAULT_PRIVILEGES = ['SELECT', 'INSERT'];

    /** Conjunto habitual de {@see self::createPartitioned()}: solo anexar (DEC-51, ADR-003 §12). */
    public const APPEND_ONLY_PRIVILEGES = ['SELECT', 'INSERT'];

    /** Acciones de borrado admitidas en una FK entre tablas de organización (DEC-50): nunca CASCADE, SET NULL ni SET DEFAULT. */
    public const FOREIGN_ACTIONS = ['no action', 'restrict'];

    /** Longitud máxima de un identificador de PostgreSQL (`NAMEDATALEN - 1`). */
    private const MAX_IDENTIFIER_LENGTH = 63;

    /**
     * Crea una tabla de organización. `$rootTable` es la tabla raíz de organizaciones (en el 0.8, `organizations`; en la
     * sonda del 0.7, `probe_organizations`): `organization_id` la referencia con `ON DELETE RESTRICT` (DEC-25), de modo
     * que un contexto inexistente no puede escribir filas huérfanas y una organización con datos no se borra por
     * accidente. La raíz debe crearse antes (orden de migraciones). El callback añade el resto de columnas, índices y
     * claves foráneas (estas últimas con {@see self::foreign()}).
     *
     * `public_id` se añade por defecto; solo se omite si la tabla figura en {@see self::TABLES_WITHOUT_PUBLIC_ID}
     * (o `$publicId = false`, solo para tablas de sonda con identificador propio: el catálogo lo vigila).
     * `$privileges` es lo que se concede a `horarios_app` (DEC-86).
     *
     * @param  Closure(Blueprint): void  $columns
     * @param  list<string>  $privileges
     */
    public static function create(string $table, string $rootTable, Closure $columns, array $privileges = self::DEFAULT_PRIVILEGES, bool $publicId = true): void
    {
        $withPublicId = $publicId && ! in_array($table, self::TABLES_WITHOUT_PUBLIC_ID, true);

        DB::connection()->getSchemaBuilder()->create($table, static function (Blueprint $blueprint) use ($rootTable, $columns, $withPublicId): void {
            $blueprint->id();
            self::addOrganizationColumn($blueprint, $rootTable);
            if ($withPublicId) {
                self::addPublicIdColumn($blueprint);
            }

            $columns($blueprint);
        });

        if ($withPublicId) {
            self::addPublicIdCheck($table);
        }
        self::enableRls($table);
        self::grant($table, $privileges);
        self::protectArchivedIfRooted($table, $rootTable);
    }

    /**
     * Crea una tabla de organización PARTICIONADA por rango de `$partitionColumn` (DEC-51, ADR-003 §12): la clave de
     * partición forma parte de la clave primaria `(id, <clave>)` y de la unicidad compuesta
     * `UNIQUE (organization_id, id, <clave>)` (PostgreSQL exige que toda unicidad incluya la clave de partición). La tabla
     * padre lleva RLS forzada, la FK `RESTRICT` a la raíz y privilegios explícitos de solo anexar; cada partición se crea
     * después con {@see self::partition()}. Sin partición `DEFAULT`: una fila fuera de rango falla de forma visible.
     * No lleva `public_id` salvo que el callback lo añada: las particionadas no se exponen por identificador (DEC-81).
     *
     * Ninguna FK puede apuntar a una tabla particionada: {@see self::foreign()} apunta a `(organization_id, id)` y aquí no
     * existe esa unicidad (lleva además la clave de partición). Válido mientras las particionadas sean hojas del modelo
     * (nada las referencia, DEC-51).
     *
     * @param  Closure(Blueprint): void  $columns  Debe definir `$partitionColumn`.
     * @param  list<string>  $privileges
     */
    public static function createPartitioned(string $table, string $rootTable, string $partitionColumn, Closure $columns, array $privileges = self::APPEND_ONLY_PRIVILEGES): void
    {
        $connection = DB::connection();
        $connection->getSchemaBuilder(); // inicializa la gramática de esquema si aún no lo está

        $blueprint = new Blueprint($connection, $table);
        $blueprint->create();
        $blueprint->bigInteger('id')->generatedAs()->always();
        self::addOrganizationColumn($blueprint, $rootTable, withUnique: false);
        $columns($blueprint);
        $blueprint->primary(['id', $partitionColumn]);
        $blueprint->unique(['organization_id', 'id', $partitionColumn]);

        $statements = $blueprint->toSql();
        // Laravel no tiene constructor de particiones: la cláusula se añade a la sentencia `create table`.
        $statements[0] .= ' partition by range ('.$connection->getSchemaGrammar()->wrap($partitionColumn).')';
        foreach ($statements as $statement) {
            $connection->statement($statement);
        }

        self::enableRls($table);
        self::grant($table, $privileges);
        // El disparador del padre lo clona PostgreSQL en cada partición al unirla (`ATTACH PARTITION`).
        self::protectArchivedIfRooted($table, $rootTable);
    }

    /**
     * Crea una partición `[$from, $to)` de una tabla creada con {@see self::createPartitioned()}, le aplica RLS forzada
     * con la política única (una partición no hereda la política para el acceso directo, ADR-002 §3) y le concede
     * EXPLÍCITAMENTE los mismos privilegios que tiene el padre, de tabla Y POR COLUMNA, a cada rol con concesión en él
     * (sin depender de valores por defecto, DEC-82; spec 0.9 DEC-117, issue #79). Solo copia al crear: un cambio posterior
     * de privilegios en el padre se aplica también a cada partición en la misma migración (lo vigila REQ-CORE-077).
     * Los límites se escriben CON desplazamiento explícito (`2026-01-01 00:00:00+00`): son instantes UTC y no dependen del
     * `TimeZone` de la sesión que migra (DEC-51, spec §7).
     *
     * No usa `CREATE TABLE … PARTITION OF`, que toma `ACCESS EXCLUSIVE` sobre el padre y detiene lecturas y escrituras:
     * crea la tabla suelta (`LIKE padre INCLUDING ALL`), la protege y la une con `ATTACH PARTITION`, que solo toma
     * `SHARE UPDATE EXCLUSIVE` en el padre. La identidad de `id` se excluye de la copia (PostgreSQL no deja unir una tabla
     * con identidad propia): la partición usa la del padre al unirse. La FK a la raíz la clona el propio `ATTACH`.
     */
    public static function partition(string $parent, string $name, string $from, string $to): void
    {
        $connection = DB::connection();
        $connection->getSchemaBuilder();
        $grammar = $connection->getSchemaGrammar();

        foreach ([$from, $to] as $bound) {
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}[+-]\d{2}(:\d{2})?$/', $bound) !== 1) {
                throw new InvalidArgumentException("El límite de partición «{$bound}» debe llevar desplazamiento explícito (p. ej. 2026-01-01 00:00:00+00).");
            }
        }

        DB::statement(sprintf(
            'CREATE TABLE %s (LIKE %s INCLUDING ALL EXCLUDING IDENTITY)',
            $grammar->wrapTable($name),
            $grammar->wrapTable($parent),
        ));

        // RLS y privilegios ANTES de unir: la partición nunca es alcanzable a través del padre sin protegerse.
        self::enableRls($name);

        self::copyPrivileges($parent, $name);

        DB::statement(sprintf(
            "ALTER TABLE %s ATTACH PARTITION %s FOR VALUES FROM ('%s') TO ('%s')",
            $grammar->wrapTable($parent),
            $grammar->wrapTable($name),
            $from,
            $to,
        ));
    }

    /**
     * Copia a la partición los privilegios del padre leídos del catálogo: los de tabla de `pg_class.relacl` y los de
     * columna de `pg_attribute.attacl` (ADR-004 §11). No sirve `information_schema.column_privileges`: lista también los
     * heredados de la tabla y los copiaría como privilegios de columna. Los del propietario no se tocan.
     */
    private static function copyPrivileges(string $parent, string $name): void
    {
        $wrapped = DB::connection()->getSchemaGrammar()->wrapTable($name);

        $grants = DB::select(<<<'SQL'
            select case a.grantee when 0 then 'PUBLIC' else quote_ident(pg_get_userbyid(a.grantee)) end as grantee,
                   a.privilege_type as privilege, null as column_name
            from pg_class c cross join lateral aclexplode(c.relacl) a
            where c.oid = ?::regclass and a.grantee <> c.relowner
            union all
            select case a.grantee when 0 then 'PUBLIC' else quote_ident(pg_get_userbyid(a.grantee)) end,
                   a.privilege_type, quote_ident(att.attname)
            from pg_attribute att
            join pg_class c on c.oid = att.attrelid
            cross join lateral aclexplode(att.attacl) a
            where c.oid = ?::regclass and att.attacl is not null and not att.attisdropped and a.grantee <> c.relowner
            SQL, [$parent, $parent]);

        foreach ($grants as $grant) {
            $privilege = $grant->column_name === null ? $grant->privilege : "{$grant->privilege} ({$grant->column_name})";
            DB::statement("GRANT {$privilege} ON TABLE {$wrapped} TO {$grant->grantee}");
        }
    }

    /**
     * Crea la tabla raíz de organizaciones (sin `organization_id`: la fila ES la organización), con RLS forzada y la
     * política propia de ADR-002 §3 (`USING (id = app.current_organization_id())`). Es una tabla compartida del registro de
     * `config/organizations.php`. No concede ningún privilegio: los de la raíz son por columna y los fija su propia
     * migración (DEC-59).
     *
     * Añade `public_id` con su `CHECK` y `UNIQUE (public_id)` (DEC-54: en la raíz la unicidad es global); `$publicId = false`
     * solo para la raíz de sonda, que tiene identificador propio. Los instantes (`created_at`, `updated_at`) los declara
     * el callback, igual que en {@see self::create()}.
     *
     * @param  Closure(Blueprint): void  $columns
     */
    public static function createRoot(string $table, Closure $columns, bool $publicId = true): void
    {
        DB::connection()->getSchemaBuilder()->create($table, static function (Blueprint $blueprint) use ($columns, $publicId): void {
            $blueprint->id();
            if ($publicId) {
                $blueprint->text('public_id')->unique();
            }
            $columns($blueprint);
        });

        if ($publicId) {
            self::addPublicIdCheck($table);
        }
        self::enableRls($table, self::ROOT_PREDICATE);
    }

    /**
     * Pone en una tabla de organización el disparador de solo lectura de las organizaciones `archivada` (DEC-77, DEC-89):
     * rechaza `INSERT`, `UPDATE` y `DELETE` de sus filas a todo rol salvo `horarios_owner`. {@see self::create()} y
     * {@see self::createPartitioned()} lo llaman solos cuando la raíz es `organizations`; una tabla escrita a mano debe
     * llamarlo, y el test de catálogo falla si no lo tiene (REQ-CORE-074).
     */
    public static function protectArchived(string $table): void
    {
        $connection = DB::connection();
        $connection->getSchemaBuilder();
        $wrapped = $connection->getSchemaGrammar()->wrapTable($table);
        $trigger = self::ARCHIVED_TRIGGER;
        $function = self::ARCHIVED_FUNCTION;

        DB::statement("CREATE TRIGGER {$trigger} BEFORE INSERT OR UPDATE OR DELETE ON {$wrapped} FOR EACH ROW EXECUTE FUNCTION {$function}()");
    }

    /**
     * Clave foránea compuesta `(organization_id, <columna>) → <padre> (organization_id, id)` (ADR-002 §4):
     * una FK simple permitiría apuntar a una fila de otra organización, porque RLS no protege la integridad
     * referencial. Crea también el índice del lado hijo `(organization_id, <columna>)` que PostgreSQL no crea solo
     * (sin él, borrar o actualizar el padre recorre toda la tabla hija); `$withIndex = false` lo omite cuando la
     * tabla ya tiene otro índice que empieza por esas dos columnas (el test de catálogo lo exige igualmente).
     *
     * `$nullable` admite una columna anulable (DEC-50, p. ej. `role_assignments.branch_id`): la FK es `MATCH SIMPLE`
     * (la de PostgreSQL por defecto), de modo que con la columna a `NULL` no se comprueba y con valor debe existir en la
     * misma organización. Los nombres de la FK y del índice son explícitos, deterministas y de 63 caracteres como máximo
     * ({@see self::constraintName()}). `$onDelete` solo admite `no action` (por defecto) o `restrict`: `CASCADE`, `SET NULL` y
     * `SET DEFAULT` borrarían o anularían filas sin pasar por el ORM ni dejar auditoría (INV-003, INV-004).
     */
    public static function foreign(Blueprint $blueprint, string $column, string $parentTable, bool $withIndex = true, bool $nullable = false, string $onDelete = 'no action'): void
    {
        $action = strtolower(trim($onDelete));
        if (! in_array($action, self::FOREIGN_ACTIONS, true)) {
            throw new InvalidArgumentException("Acción de borrado «{$onDelete}» no admitida en una FK de organización: solo ".implode(' o ', self::FOREIGN_ACTIONS).' (DEC-50).');
        }

        $blueprint->unsignedBigInteger($column)->nullable($nullable);
        $foreign = $blueprint->foreign(['organization_id', $column], self::constraintName($blueprint->getTable(), $column, 'foreign'))
            ->references(['organization_id', 'id'])
            ->on($parentTable);
        if ($action === 'restrict') {
            $foreign->restrictOnDelete();
        }

        if ($withIndex) {
            $blueprint->index(['organization_id', $column], self::constraintName($blueprint->getTable(), $column, 'index'));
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

    /**
     * Concede a `horarios_app` los privilegios indicados sobre la tabla y, si puede insertar, el uso de la secuencia de su
     * `id` (sin él el `nextval()` del `DEFAULT` falla). Solo `SELECT`, `INSERT`, `UPDATE` y `DELETE`: cualquier otro valor
     * lanza. Los privilegios por columna (`UPDATE (col)`) los concede la migración de la tabla, no el ayudante.
     *
     * @param  list<string>  $privileges
     */
    public static function grant(string $table, array $privileges): void
    {
        $privileges = array_values(array_unique(array_map('strtoupper', $privileges)));
        $invalid = array_diff($privileges, self::GRANTABLE_PRIVILEGES);
        if ($invalid !== []) {
            throw new InvalidArgumentException('Privilegio no concedible por el ayudante: '.implode(', ', $invalid).' (solo '.implode(', ', self::GRANTABLE_PRIVILEGES).').');
        }
        if ($privileges === []) {
            return;
        }

        $connection = DB::connection();
        $connection->getSchemaBuilder();
        $wrapped = $connection->getSchemaGrammar()->wrapTable($table);
        $role = self::APP_ROLE;

        DB::statement('GRANT '.implode(', ', $privileges)." ON TABLE {$wrapped} TO {$role}");

        if (in_array('INSERT', $privileges, true)) {
            $sequence = DB::selectOne('select pg_get_serial_sequence(?, ?) as name', [$table, 'id'])?->name;
            if (is_string($sequence)) {
                DB::statement("GRANT USAGE ON SEQUENCE {$sequence} TO {$role}");
            }
        }
    }

    public static function drop(string $table): void
    {
        DB::connection()->getSchemaBuilder()->dropIfExists($table);
    }

    /**
     * {@see self::drop()} para el `down()` de una tabla cuyas filas no se pueden perder (rastro de auditoría, INV-003):
     * solo borra si ni la tabla ni sus particiones tienen almacenamiento (`pg_relation_size`). No sirve `count(*)`: con RLS
     * forzada y sin contexto el propietario ve cero filas. El bloqueo exclusivo (de la tabla raíz si es una partición)
     * impide que entre una fila entre la comprobación y el borrado. Es conservador: también se niega si las filas se
     * insertaron y se revirtieron o borraron y el espacio no se ha liberado.
     */
    public static function dropIfWithoutStorage(string $table): void
    {
        DB::transaction(static function () use ($table): void {
            $found = DB::selectOne(
                'select coalesce(pg_partition_root(to_regclass(?)), to_regclass(?))::text as root',
                [$table, $table],
            )?->root;
            if ($found === null) {
                return;
            }
            DB::statement("LOCK TABLE {$found} IN ACCESS EXCLUSIVE MODE");

            $bytes = (int) DB::selectOne(
                'select pg_relation_size(t.oid) + coalesce((select sum(pg_relation_size(p.relid)) from pg_partition_tree(t.oid) p where p.relid <> t.oid), 0) as bytes
                 from (select to_regclass(?) as oid) t',
                [$table],
            )?->bytes;
            if ($bytes > 0) {
                throw new RuntimeException("No se borra «{$table}»: tiene datos almacenados ({$bytes} bytes). El rastro de auditoría no se destruye con una reversión: revierte el código y deja el esquema (RUNBOOK.md).");
            }

            self::drop($table);
        });
    }

    /**
     * Nombre de la FK o del índice de {@see self::foreign()}: `<tabla>_organization_id_<columna>_<sufijo>` (el de Laravel).
     * PostgreSQL TRUNCA en silencio a 63 bytes, y dos columnas con el mismo comienzo colisionarían: cuando no cabe, se
     * recorta el nombre y se le añade un hash corto del nombre completo antes del sufijo.
     */
    private static function constraintName(string $table, string $column, string $suffix): string
    {
        $stem = str_replace(['-', '.'], '_', strtolower("{$table}_organization_id_{$column}"));
        $name = "{$stem}_{$suffix}";
        if (strlen($name) <= self::MAX_IDENTIFIER_LENGTH) {
            return $name;
        }

        $tail = '_'.substr(hash('sha256', $name), 0, 8).'_'.$suffix;

        return substr($stem, 0, self::MAX_IDENTIFIER_LENGTH - strlen($tail)).$tail;
    }

    private static function protectArchivedIfRooted(string $table, string $rootTable): void
    {
        if ($rootTable === self::ROOT_TABLE) {
            self::protectArchived($table);
        }
    }

    private static function addOrganizationColumn(Blueprint $blueprint, string $rootTable, bool $withUnique = true): void
    {
        $blueprint->unsignedBigInteger('organization_id')
            ->default(DB::raw('app.current_organization_id()'));
        if ($withUnique) {
            $blueprint->unique(['organization_id', 'id']);
        }
        $blueprint->foreign('organization_id')->references('id')->on($rootTable)->restrictOnDelete();
    }

    private static function addPublicIdColumn(Blueprint $blueprint): void
    {
        $blueprint->text('public_id');
        $blueprint->unique(['organization_id', 'public_id']);
    }

    private static function addPublicIdCheck(string $table): void
    {
        $connection = DB::connection();
        $connection->getSchemaBuilder();
        $wrapped = $connection->getSchemaGrammar()->wrapTable($table);
        $pattern = self::PUBLIC_ID_PATTERN;

        DB::statement("ALTER TABLE {$wrapped} ADD CONSTRAINT {$table}_public_id_format CHECK (public_id ~ '{$pattern}')");
    }
}
