<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Inspector del catálogo de PostgreSQL para el aislamiento por organización (ADR-002 §9, T-10; REQ-CORE-008,
 * 033, 034, 035 y 036). Devuelve las violaciones por categoría; un esquema correcto devuelve listas vacías.
 *
 * Nace en el paso 0.7 y lo reutiliza el generador de módulos (0.10). El predicado esperado se escribe aquí a
 * propósito (no se importa del ayudante de migración): si el ayudante se altera, el catálogo lo detecta. Lo mismo vale
 * para la lista cerrada de tablas sin `public_id`, el patrón de `public_id` y los tipos prohibidos (paso 0.8, REQ-CORE-061
 * a 066).
 */
final class RlsCatalog
{
    /** Salida de `pg_get_expr` para el predicado de ADR-002 §3. */
    public const EXPECTED_PREDICATE = '(organization_id = app.current_organization_id())';

    public const POLICY = 'organization_isolation';

    /** Salida de `pg_get_expr` para el predicado de la raíz (ADR-002 §3, REQ-CORE-060). */
    public const EXPECTED_ROOT_PREDICATE = '(id = app.current_organization_id())';

    /** Tabla raíz real: las tablas de organización que la referencian llevan el disparador de archivada (REQ-CORE-074). */
    public const ROOT_TABLE = 'organizations';

    public const ARCHIVED_FUNCTION = 'app.reject_archived_organization_writes';

    /** `pg_trigger.tgtype`: ROW (1) | BEFORE (2) | INSERT (4) | DELETE (8) | UPDATE (16). */
    private const ARCHIVED_TRIGGER_TYPE = 31;

    /** Lista cerrada de tablas de organización sin `public_id` (DEC-54, DEC-81), escrita aquí a propósito. */
    public const WITHOUT_PUBLIC_ID = ['role_permissions', 'module_subscriptions', 'audit_logs'];

    /** Fragmento literal del `CHECK` de formato de `public_id` (ULID en minúsculas, DEC-54). */
    public const PUBLIC_ID_PATTERN = "'^[0-7][0-9a-hjkmnp-tv-z]{25}$'";

    /** Tipos prohibidos en tablas de organización, raíz y catálogos (DEC-60, REQ-CORE-066). */
    public const FORBIDDEN_TYPES = '/character varying|\bcharacter\b|timestamp(\(\d+\))? without time zone|\breal\b|double precision|\bmoney\b/';

    /**
     * Únicas unicidades de una tabla de organización que pueden no incluir `organization_id` (D-49, DEC-68; ADR-003 §6;
     * REQ-CORE-083): «tabla (columnas)». Escritas aquí a propósito; ampliar la lista exige una decisión.
     */
    public const GLOBAL_UNIQUES = ['users (email_normalized)', 'user_identities (entra_tenant_id, entra_object_id)'];

    /** Los tres roles de la aplicación que no son propietarios (D-45 y D-50). */
    public const APP_ROLES = ['horarios_app', 'horarios_platform', 'horarios_resolver'];

    /** Tablas de sonda (DEC-74): solo existen en tests y llevan su propio identificador; no se les exige `public_id`. */
    private const PROBE_PREFIX = 'probe_';

    /**
     * @param  list<string>|null  $only  Si se indica, solo estas tablas (REQ-CORE-035: la sonda creada con el ayudante).
     * @return array{rls: list<string>, partitions: list<string>, unique: list<string>, foreign_keys: list<string>, organization_fk: list<string>, fk_index: list<string>, shared: list<string>, views: list<string>, security_definer: list<string>, organization_column: list<string>, public_id: list<string>, fk_actions: list<string>, types: list<string>, root: list<string>, archived_trigger: list<string>, global_unique: list<string>}
     */
    public static function violations(?string $connection = null, ?array $only = null): array
    {
        $db = DB::connection($connection);
        $sharedTables = array_keys((array) config('organizations.shared_tables'));
        $allowedDefiners = (array) config('organizations.security_definer_functions');

        $result = ['rls' => [], 'partitions' => [], 'unique' => [], 'foreign_keys' => [], 'organization_fk' => [], 'fk_index' => [], 'shared' => [], 'views' => [], 'security_definer' => [], 'organization_column' => [], 'public_id' => [], 'fk_actions' => [], 'types' => [], 'root' => [], 'archived_trigger' => [], 'global_unique' => []];

        /** @var array<int, object{oid: int, relname: string, relkind: string, relispartition: bool, relrowsecurity: bool, relforcerowsecurity: bool, org_attnum: int|null, id_attnum: int|null}> $tables */
        $tables = [];
        $rows = $db->select(<<<'SQL'
            select c.oid::int as oid, c.relname, c.relkind, c.relispartition, c.relrowsecurity, c.relforcerowsecurity,
                   (select a.attnum from pg_attribute a where a.attrelid = c.oid and a.attname = 'organization_id' and not a.attisdropped)::int as org_attnum,
                   (select a.attnum from pg_attribute a where a.attrelid = c.oid and a.attname = 'id' and not a.attisdropped)::int as id_attnum
            from pg_class c
            join pg_namespace n on n.oid = c.relnamespace
            where n.nspname = 'public' and c.relkind in ('r', 'p')
            order by c.relname
            SQL);
        foreach ($rows as $row) {
            $tables[(int) $row->oid] = $row;
        }

        foreach ($tables as $oid => $table) {
            $name = $table->relname;
            $inScope = $only === null || in_array($name, $only, true);
            $isShared = in_array($name, $sharedTables, true);
            $isOrg = $table->org_attnum !== null;

            // REQ-CORE-066 (DEC-60): ningún tipo prohibido en tablas de organización, raíz y catálogos; las del framework del
            // registro (ADR-002 §7.5) y las particiones (heredan la definición del padre) quedan fuera.
            if ($inScope && ! $table->relispartition && (config('organizations.shared_tables')[$name] ?? null) !== 'framework') {
                $columns = $db->select(<<<'SQL'
                    select a.attname, format_type(a.atttypid, a.atttypmod) as type
                    from pg_attribute a where a.attrelid = ? and a.attnum > 0 and not a.attisdropped
                    SQL, [$oid]);
                foreach ($columns as $column) {
                    if (preg_match(self::FORBIDDEN_TYPES, $column->type) === 1) {
                        $result['types'][] = "{$name}.{$column->attname}: tipo prohibido {$column->type} (DEC-60)";
                    }
                }
            }

            if ($isOrg && $isShared) {
                if ($inScope) {
                    $result['shared'][] = "{$name}: es compartida pero lleva organization_id (nombre reservado a la columna de propiedad)";
                }

                continue;
            }
            // REQ-CORE-060: la raíz no lleva organization_id, pero sí RLS forzada con su política única por `id`.
            if ($inScope && (config('organizations.shared_tables')[$name] ?? null) === 'raiz') {
                $result['root'] = [...$result['root'], ...self::policyViolations($db, $table, self::EXPECTED_ROOT_PREDICATE)];
            }

            if (! $isOrg) {
                if ($inScope && ! $isShared && ! $table->relispartition) {
                    $result['shared'][] = "{$name}: no es de organización (sin organization_id) ni figura en el registro de tablas compartidas";
                }

                continue;
            }
            if (! $inScope) {
                continue;
            }

            $bucket = $table->relispartition ? 'partitions' : 'rls';
            $result[$bucket] = [...$result[$bucket], ...self::policyViolations($db, $table, self::EXPECTED_PREDICATE)];

            // REQ-CORE-074 (DEC-77): toda tabla o partición que referencia la raíz real tiene el disparador de solo lectura
            // de las archivadas, completo (BEFORE, por fila, INSERT, UPDATE y DELETE), habilitado y sin condición ni columnas.
            if (self::referencesRoot($db, $oid, (int) $table->org_attnum)) {
                $trigger = $db->selectOne(<<<'SQL'
                    select 1 as ok from pg_trigger t join pg_proc p on p.oid = t.tgfoid join pg_namespace n on n.oid = p.pronamespace
                    where t.tgrelid = ? and not t.tgisinternal and n.nspname || '.' || p.proname = ?
                      and t.tgtype = ? and t.tgenabled in ('O', 'A') and t.tgqual is null and t.tgattr::text = ''
                    SQL, [$oid, self::ARCHIVED_FUNCTION, self::ARCHIVED_TRIGGER_TYPE]);
                if ($trigger === null) {
                    $result['archived_trigger'][] = "{$name}: sin el disparador de solo lectura de organizaciones archivadas (DEC-77)";
                }
            }

            if ($table->relispartition) {
                continue;
            }

            // REQ-CORE-063 (issue #29): `organization_id` es bigint NOT NULL con DEFAULT app.current_organization_id(), también
            // en una tabla escrita a mano sin el ayudante.
            $orgColumn = $db->selectOne(<<<'SQL'
                select format_type(a.atttypid, a.atttypmod) as type, a.attnotnull, pg_get_expr(d.adbin, d.adrelid) as def
                from pg_attribute a left join pg_attrdef d on d.adrelid = a.attrelid and d.adnum = a.attnum
                where a.attrelid = ? and a.attnum = ?
                SQL, [$oid, $table->org_attnum]);
            if ($orgColumn === null || $orgColumn->type !== 'bigint') {
                $result['organization_column'][] = "{$name}: organization_id debe ser bigint (es ".($orgColumn->type ?? '?').')';
            }
            if ($orgColumn === null || ! $orgColumn->attnotnull) {
                $result['organization_column'][] = "{$name}: organization_id admite nulos";
            }
            if ($orgColumn === null || $orgColumn->def !== 'app.current_organization_id()') {
                $result['organization_column'][] = "{$name}: organization_id sin DEFAULT app.current_organization_id() (tiene ".($orgColumn->def ?? 'ninguno').')';
            }

            // Unicidad compuesta (organization_id, id): destino de las claves foráneas compuestas. En una tabla
            // PARTICIONADA, PostgreSQL exige la clave de partición en toda unicidad: (organization_id, id, clave) (DEC-51).
            $expectedKey = [$table->org_attnum, $table->id_attnum];
            if ($table->relkind === 'p') {
                $partitionKey = $db->selectOne('select partattrs::text as keys from pg_partitioned_table where partrelid = ?', [$oid]);
                $keyColumns = array_map('intval', explode(' ', trim((string) ($partitionKey->keys ?? ''))));
                $expectedKey = [...$expectedKey, ...array_values(array_diff($keyColumns, $expectedKey))];
            }
            $unique = $db->select(<<<'SQL'
                select 1 from pg_index
                where indrelid = ? and indisunique and indpred is null and indnatts = ? and indkey::text = ?
                SQL, [$oid, count($expectedKey), implode(' ', $expectedKey)]);
            if ($unique === [] || $table->id_attnum === null) {
                $result['unique'][] = count($expectedKey) > 2
                    ? "{$name}: sin UNIQUE (organization_id, id, clave de partición)"
                    : "{$name}: sin UNIQUE (organization_id, id)";
            }

            // REQ-CORE-083 (ADR-003 §6): toda unicidad (restricción o índice, total o parcial) incluye `organization_id`, salvo
            // la lista cerrada y la clave primaria subrogada (la que contiene `id`). La sonda tiene identificador global.
            if (! str_starts_with($name, self::PROBE_PREFIX)) {
                $uniques = $db->select(<<<'SQL'
                    select i.indisprimary, i.indkey::text as indkey, c.relname as index_name,
                           (select string_agg(coalesce(a.attname, '<expresión>'), ', ' order by k.ord)
                            from unnest(i.indkey::int2[]) with ordinality as k(attnum, ord)
                            left join pg_attribute a on a.attrelid = i.indrelid and a.attnum = k.attnum
                            where k.ord <= i.indnkeyatts) as columns,
                           i.indnkeyatts as keys
                    from pg_index i join pg_class c on c.oid = i.indexrelid
                    where i.indrelid = ? and i.indisunique
                    SQL, [$oid]);
                foreach ($uniques as $index) {
                    $keys = array_slice(array_map('intval', explode(' ', trim((string) $index->indkey))), 0, (int) $index->keys);
                    if (in_array($table->org_attnum, $keys, true)
                        || ($index->indisprimary && in_array($table->id_attnum, $keys, true))
                        || in_array("{$name} ({$index->columns})", self::GLOBAL_UNIQUES, true)) {
                        continue;
                    }
                    $result['global_unique'][] = "{$name}.{$index->index_name}: unicidad ({$index->columns}) sin organization_id y fuera de la lista cerrada";
                }
            }

            // REQ-CORE-062 y 063 (DEC-54): `public_id` text NOT NULL con su CHECK de ULID en minúsculas y UNIQUE
            // (organization_id, public_id); sin él solo la lista cerrada de no expuestas. La sonda tiene identificador propio.
            if (! str_starts_with($name, self::PROBE_PREFIX)) {
                $publicId = $db->selectOne(<<<'SQL'
                    select a.attnum::int as attnum, format_type(a.atttypid, a.atttypmod) as type, a.attnotnull
                    from pg_attribute a where a.attrelid = ? and a.attname = 'public_id' and not a.attisdropped
                    SQL, [$oid]);
                if ($publicId === null) {
                    if (! in_array($name, self::WITHOUT_PUBLIC_ID, true)) {
                        $result['public_id'][] = "{$name}: sin public_id y no figura en la lista cerrada de tablas no expuestas";
                    }
                } else {
                    if ($publicId->type !== 'text' || ! $publicId->attnotnull) {
                        $result['public_id'][] = "{$name}: public_id debe ser text NOT NULL";
                    }
                    $checks = $db->select("select pg_get_constraintdef(oid) as def from pg_constraint where conrelid = ? and contype = 'c'", [$oid]);
                    $hasCheck = array_filter($checks, fn ($c) => str_contains($c->def, 'public_id') && str_contains($c->def, self::PUBLIC_ID_PATTERN));
                    if ($hasCheck === []) {
                        $result['public_id'][] = "{$name}: public_id sin el CHECK de ULID en minúsculas";
                    }
                    $publicUnique = $db->select(
                        'select 1 from pg_index where indrelid = ? and indisunique and indpred is null and indnatts = 2 and indkey::text = ?',
                        [$oid, $table->org_attnum.' '.$publicId->attnum],
                    );
                    if ($publicUnique === []) {
                        $result['public_id'][] = "{$name}: sin UNIQUE (organization_id, public_id)";
                    }
                }
            }

            // DEC-25: `organization_id` referencia la tabla raíz (una sin `organization_id`) con ON DELETE RESTRICT.
            $rootFk = $db->select(<<<'SQL'
                select con.confdeltype, ref.relname,
                       exists (select 1 from pg_attribute r where r.attrelid = ref.oid and r.attname = 'organization_id' and not r.attisdropped) as ref_is_org,
                       (select a.attnum from pg_attribute a where a.attrelid = ref.oid and a.attname = 'id')::int as ref_id
                from pg_constraint con join pg_class ref on ref.oid = con.confrelid
                where con.conrelid = ? and con.contype = 'f' and con.conkey::text = ?
                SQL, [$oid, '{'.$table->org_attnum.'}']);
            $validRoot = array_filter($rootFk, fn ($fk) => $fk->confdeltype === 'r' && ! $fk->ref_is_org);
            if ($validRoot === []) {
                $result['organization_fk'][] = "{$name}: organization_id debe referenciar la tabla raíz con ON DELETE RESTRICT (DEC-25)";
            }
        }

        // REQ-CORE-065 (DEC-50, ADR-003 §4): toda FK de una tabla de organización, de la raíz o de un catálogo es NO ACTION o
        // RESTRICT en borrado y en actualización, nunca CASCADE, SET NULL (tampoco `SET NULL (columna)`) ni SET DEFAULT, y
        // nunca MATCH FULL. Las tablas del framework del registro quedan fuera.
        $actions = $db->select(<<<'SQL'
            select con.conname, con.conrelid::int as child, con.confdeltype, con.confupdtype, con.confmatchtype,
                   (con.confdelsetcols is not null) as set_columns
            from pg_constraint con join pg_class c on c.oid = con.conrelid join pg_namespace n on n.oid = c.relnamespace
            where con.contype = 'f' and n.nspname = 'public'
            SQL);
        foreach ($actions as $fk) {
            $child = $tables[(int) $fk->child] ?? null;
            if ($child === null || ($only !== null && ! in_array($child->relname, $only, true))
                || (config('organizations.shared_tables')[$child->relname] ?? null) === 'framework') {
                continue;
            }
            $labels = ['a' => 'NO ACTION', 'r' => 'RESTRICT', 'c' => 'CASCADE', 'n' => 'SET NULL', 'd' => 'SET DEFAULT'];
            if (! in_array($fk->confdeltype, ['a', 'r'], true) || $fk->set_columns) {
                $result['fk_actions'][] = "{$child->relname}.{$fk->conname}: ON DELETE ".($labels[$fk->confdeltype] ?? $fk->confdeltype).($fk->set_columns ? ' (columnas)' : '').' prohibido (solo NO ACTION o RESTRICT)';
            }
            if (! in_array($fk->confupdtype, ['a', 'r'], true)) {
                $result['fk_actions'][] = "{$child->relname}.{$fk->conname}: ON UPDATE ".($labels[$fk->confupdtype] ?? $fk->confupdtype).' prohibido (solo NO ACTION o RESTRICT)';
            }
            if ($fk->confmatchtype === 'f') {
                $result['fk_actions'][] = "{$child->relname}.{$fk->conname}: MATCH FULL prohibido";
            }
        }

        // FK entre tablas de organización: deben ser compuestas con organization_id en la misma posición.
        $fks = $db->select(<<<'SQL'
            select con.conname, con.conrelid::int as child, con.confrelid::int as parent, con.conkey::text as ckey, con.confkey::text as pkey
            from pg_constraint con
            join pg_class c on c.oid = con.conrelid join pg_namespace n on n.oid = c.relnamespace
            where con.contype = 'f' and n.nspname = 'public'
            SQL);
        foreach ($fks as $fk) {
            $child = $tables[(int) $fk->child] ?? null;
            $parent = $tables[(int) $fk->parent] ?? null;
            if ($child === null || $parent === null || $child->org_attnum === null || $parent->org_attnum === null) {
                continue;
            }
            if ($only !== null && ! in_array($child->relname, $only, true)) {
                continue;
            }
            $childKey = array_map('intval', explode(',', trim($fk->ckey, '{}')));
            $parentKey = array_map('intval', explode(',', trim($fk->pkey, '{}')));
            $ok = false;
            foreach ($childKey as $i => $attnum) {
                if ($attnum === $child->org_attnum && ($parentKey[$i] ?? null) === $parent->org_attnum) {
                    $ok = true;
                }
            }
            if (! $ok) {
                $result['foreign_keys'][] = "{$child->relname}.{$fk->conname}: FK hacia {$parent->relname} sin organization_id (debe ser compuesta)";

                continue;
            }

            // db#1: toda FK compuesta necesita un índice del lado hijo cuyas primeras columnas sean las de la FK, en su orden.
            if (count($childKey) > 1) {
                $covering = $db->select(
                    'select indkey::text as indkey from pg_index where indrelid = ? and indpred is null and indexprs is null',
                    [$fk->child],
                );
                $covered = false;
                foreach ($covering as $index) {
                    $columns = array_map('intval', explode(' ', trim((string) $index->indkey)));
                    if (array_slice($columns, 0, count($childKey)) === $childKey) {
                        $covered = true;
                    }
                }
                if (! $covered) {
                    $result['fk_index'][] = "{$child->relname}.{$fk->conname}: la FK compuesta no tiene un índice hijo que empiece por sus columnas";
                }
            }
        }

        // Vistas: security_invoker; vistas materializadas sobre tablas de organización: prohibidas.
        foreach ($db->select("select c.relname, c.reloptions::text as opts from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = 'public' and c.relkind = 'v'") as $view) {
            if (! preg_match('/security_invoker=(true|on)/', (string) $view->opts)) {
                $result['views'][] = "{$view->relname}: vista sin security_invoker";
            }
        }
        $matviews = $db->select(<<<'SQL'
            select distinct mv.relname, t.relname as tname
            from pg_class mv
            join pg_namespace n on n.oid = mv.relnamespace
            join pg_rewrite rw on rw.ev_class = mv.oid
            join pg_depend d on d.objid = rw.oid and d.classid = 'pg_rewrite'::regclass and d.refclassid = 'pg_class'::regclass
            join pg_class t on t.oid = d.refobjid and t.relkind in ('r', 'p')
            where n.nspname = 'public' and mv.relkind = 'm'
            SQL);
        foreach ($matviews as $mv) {
            foreach ($tables as $table) {
                if ($table->relname === $mv->tname && $table->org_attnum !== null) {
                    $result['views'][] = "{$mv->relname}: vista materializada sobre la tabla de organización {$mv->tname}";
                }
            }
        }

        // Funciones SECURITY DEFINER: solo las del registro, con search_path fijado.
        $definers = $db->select(<<<'SQL'
            select n.nspname, p.proname, p.proconfig::text as cfg
            from pg_proc p join pg_namespace n on n.oid = p.pronamespace
            where p.prosecdef and n.nspname in ('public', 'app')
              and not exists (select 1 from pg_depend d where d.objid = p.oid and d.deptype = 'e')
            SQL);
        foreach ($definers as $fn) {
            $qualified = "{$fn->nspname}.{$fn->proname}";
            if (! in_array($qualified, $allowedDefiners, true)) {
                $result['security_definer'][] = "{$qualified}: SECURITY DEFINER fuera del registro";
            } elseif (! str_contains((string) $fn->cfg, 'search_path=')) {
                $result['security_definer'][] = "{$qualified}: SECURITY DEFINER sin search_path fijado";
            }
        }

        return $result;
    }

    /**
     * REQ-CORE-064 (DEC-48): toda tabla de organización del producto (las de sonda, `probe_*`, quedan fuera) referencia la
     * raíz real `organizations` con `ON DELETE RESTRICT`.
     *
     * @return list<string>
     */
    public static function rootReferenceViolations(?string $connection = null): array
    {
        $db = DB::connection($connection);
        $violations = [];
        $tables = $db->select(<<<'SQL'
            select c.oid::int as oid, c.relname, a.attnum::int as org_attnum
            from pg_class c join pg_namespace n on n.oid = c.relnamespace
            join pg_attribute a on a.attrelid = c.oid and a.attname = 'organization_id' and not a.attisdropped
            where n.nspname = 'public' and c.relkind in ('r', 'p')
            order by c.relname
            SQL);
        foreach ($tables as $table) {
            if (str_starts_with($table->relname, self::PROBE_PREFIX)) {
                continue;
            }
            if (! self::referencesRoot($db, (int) $table->oid, (int) $table->org_attnum, restrict: true)) {
                $violations[] = "{$table->relname}: organization_id debe referenciar ".self::ROOT_TABLE.' con ON DELETE RESTRICT';
            }
        }

        return $violations;
    }

    private static function referencesRoot(ConnectionInterface $db, int $oid, int $orgAttnum, bool $restrict = false): bool
    {
        return $db->selectOne(
            "select 1 as ok from pg_constraint where conrelid = ? and contype = 'f' and conkey::text = ? and confrelid = to_regclass(?)".($restrict ? " and confdeltype = 'r'" : ''),
            [$oid, '{'.$orgAttnum.'}', 'public.'.self::ROOT_TABLE],
        ) !== null;
    }

    /**
     * ENABLE, FORCE y una única política permisiva, para todo y para PUBLIC, con el predicado exacto en USING y WITH CHECK.
     *
     * @param  object{oid: int, relname: string, relrowsecurity: bool, relforcerowsecurity: bool}  $table
     * @return list<string>
     */
    private static function policyViolations(ConnectionInterface $db, object $table, string $predicate): array
    {
        $name = $table->relname;
        $violations = [];
        if (! $table->relrowsecurity) {
            $violations[] = "{$name}: sin ENABLE ROW LEVEL SECURITY";
        }
        if (! $table->relforcerowsecurity) {
            $violations[] = "{$name}: sin FORCE ROW LEVEL SECURITY";
        }

        $policies = $db->select(<<<'SQL'
            select polname, polcmd, polpermissive, polroles::text as polroles,
                   pg_get_expr(polqual, polrelid) as qual, pg_get_expr(polwithcheck, polrelid) as wcheck
            from pg_policy where polrelid = ?
            SQL, [$table->oid]);
        if (count($policies) !== 1) {
            $violations[] = "{$name}: debe tener exactamente una política y tiene ".count($policies);
        }
        foreach ($policies as $policy) {
            if ($policy->polname !== self::POLICY || $policy->polcmd !== '*' || ! $policy->polpermissive || $policy->polroles !== '{0}') {
                $violations[] = "{$name}: la política {$policy->polname} no es la política única «".self::POLICY.'» (ALL, permisiva, PUBLIC)';
            }
            if ($policy->qual !== $predicate) {
                $violations[] = "{$name}: USING no es el predicado exacto: ".($policy->qual ?? 'NULL');
            }
            if ($policy->wcheck !== $predicate) {
                $violations[] = "{$name}: WITH CHECK no es el predicado exacto: ".($policy->wcheck ?? 'NULL');
            }
        }

        return $violations;
    }

    /**
     * Privilegios de `horarios_app`, `horarios_platform`, `horarios_resolver` y PUBLIC sobre TODAS las tablas, particiones,
     * vistas y secuencias del esquema `public` (incluidos los privilegios por columna), comparados con una LISTA CERRADA
     * (REQ-CORE-061 y 077; DEC-82, DEC-86; ADR-003 §7.8). La concesión del propietario a sí mismo no cuenta. Cualquier
     * privilegio que no figure en `$expected`, de cualquiera de esos roles o de PUBLIC, es una violación; también lo es
     * uno esperado que falte.
     *
     * @param  array<string, array<string, list<string>>>  $expected  «objeto» o «objeto.columna» => rol => privilegios.
     * @return list<string>
     */
    public static function privilegeViolations(array $expected, ?string $connection = null): array
    {
        $rows = DB::connection($connection)->select(<<<'SQL'
            select c.relname as object, null::text as col, case a.grantee when 0 then 'PUBLIC' else pg_get_userbyid(a.grantee) end as grantee, a.privilege_type
            from pg_class c join pg_namespace n on n.oid = c.relnamespace
            cross join lateral aclexplode(coalesce(c.relacl, acldefault((case when c.relkind = 'S' then 's' else 'r' end)::"char", c.relowner))) a
            where n.nspname = 'public' and c.relkind in ('r', 'p', 'v', 'm', 'S') and a.grantee <> c.relowner
            union all
            select c.relname, att.attname, case a.grantee when 0 then 'PUBLIC' else pg_get_userbyid(a.grantee) end, a.privilege_type
            from pg_attribute att join pg_class c on c.oid = att.attrelid join pg_namespace n on n.oid = c.relnamespace
            cross join lateral aclexplode(att.attacl) a
            where n.nspname = 'public' and att.attacl is not null and not att.attisdropped and a.grantee <> c.relowner
            SQL);

        $actual = [];
        foreach ($rows as $row) {
            $key = $row->col === null ? $row->object : "{$row->object}.{$row->col}";
            $actual[$key][$row->grantee][] = $row->privilege_type;
        }

        return self::compare($actual, $expected, 'privilegios');
    }

    /**
     * `EXECUTE` sobre cada función del esquema `public` y `app` (que no sea de una extensión) frente a una lista cerrada
     * de roles (DEC-88, REQ-CORE-061): PostgreSQL concede `EXECUTE` a PUBLIC al crear una función, así que una función
     * sin `REVOKE` explícito aparece con PUBLIC. La concesión al propietario no cuenta.
     *
     * @param  array<string, list<string>>  $expected  «esquema.función(argumentos)» => roles con EXECUTE.
     * @return list<string>
     */
    public static function functionViolations(array $expected, ?string $connection = null): array
    {
        $rows = DB::connection($connection)->select(<<<'SQL'
            select n.nspname || '.' || p.proname || '(' || pg_get_function_identity_arguments(p.oid) || ')' as fn,
                   case a.grantee when 0 then 'PUBLIC' else pg_get_userbyid(a.grantee) end as grantee
            from pg_proc p join pg_namespace n on n.oid = p.pronamespace
            cross join lateral aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) a
            where n.nspname in ('public', 'app') and p.prokind in ('f', 'p') and a.privilege_type = 'EXECUTE' and a.grantee <> p.proowner
              and not exists (select 1 from pg_depend d where d.objid = p.oid and d.deptype = 'e')
            SQL);

        $actual = [];
        foreach ($rows as $row) {
            $actual[$row->fn][$row->grantee][] = 'EXECUTE';
        }
        $wanted = [];
        foreach ($expected as $function => $roles) {
            foreach ($roles as $role) {
                $wanted[$function][$role] = ['EXECUTE'];
            }
        }

        return self::compare($actual, $wanted, 'EXECUTE');
    }

    /**
     * Valores por defecto de privilegios (`pg_default_acl`; DEC-82, DEC-86, DEC-88; ADR-003 §7.8): ninguna entrada concede
     * nada a `horarios_app`, `horarios_platform`, `horarios_resolver` ni a PUBLIC, SALVO la autoconcesión de cada entrada a
     * su propio rol propietario (la que PostgreSQL deja al materializar `REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC`), y solo
     * esa. Además, `horarios_owner` y `horarios_platform` deben tener esa entrada global de funciones (sin ella, las
     * funciones nuevas nacerían ejecutables por PUBLIC).
     *
     * @param  list<object{owner: string, type: string, schema: string, grantee: string, privilege: string}>|null  $rows  Para probar el detector con entradas que la base no deja crear (p. ej. de otro propietario); null = la base.
     * @return list<string>
     */
    public static function defaultAclViolations(?string $connection = null, ?array $rows = null): array
    {
        $rows ??= DB::connection($connection)->select(<<<'SQL'
            select pg_get_userbyid(d.defaclrole) as owner, d.defaclobjtype as type, d.defaclnamespace::regnamespace::text as schema,
                   case a.grantee when 0 then 'PUBLIC' else pg_get_userbyid(a.grantee) end as grantee, a.privilege_type as privilege
            from pg_default_acl d cross join lateral aclexplode(d.defaclacl) a
            SQL);

        $violations = [];
        $selfGranted = [];
        foreach ($rows as $row) {
            if ($row->grantee === $row->owner) {
                if ($row->type === 'f' && $row->schema === '-' && $row->privilege === 'EXECUTE') {
                    $selfGranted[$row->owner] = true;
                }

                continue;   // autoconcesión al propio propietario: no es una concesión a otro rol
            }
            $violations[] = "pg_default_acl: {$row->owner} concede {$row->privilege} sobre «{$row->type}» (esquema {$row->schema}) a {$row->grantee}";
        }
        foreach (['horarios_owner', 'horarios_platform'] as $owner) {
            if (! isset($selfGranted[$owner])) {
                $violations[] = "pg_default_acl: falta ALTER DEFAULT PRIVILEGES FOR ROLE {$owner} REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC (las funciones nuevas serían ejecutables por PUBLIC)";
            }
        }

        return $violations;
    }

    /**
     * @param  array<string, array<string, list<string>>>  $actual
     * @param  array<string, array<string, list<string>>>  $expected
     * @return list<string>
     */
    private static function compare(array $actual, array $expected, string $label): array
    {
        $violations = [];
        foreach (array_unique([...array_keys($actual), ...array_keys($expected)]) as $object) {
            foreach (array_unique([...array_keys($actual[$object] ?? []), ...array_keys($expected[$object] ?? [])]) as $role) {
                $have = $actual[$object][$role] ?? [];
                $want = $expected[$object][$role] ?? [];
                sort($have);
                sort($want);
                if ($have !== $want) {
                    $violations[] = "{$object}: {$role} tiene {$label} [".implode(', ', $have).'] y la lista cerrada dice ['.implode(', ', $want).']';
                }
            }
        }

        return $violations;
    }
}
