<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Inspector del catálogo de PostgreSQL para el aislamiento por organización (ADR-002 §9, T-10; REQ-CORE-008,
 * 033, 034, 035 y 036). Devuelve las violaciones por categoría; un esquema correcto devuelve listas vacías.
 *
 * Nace en el paso 0.7 y lo reutiliza el generador de módulos (0.10). El predicado esperado se escribe aquí a
 * propósito (no se importa del ayudante de migración): si el ayudante se altera, el catálogo lo detecta.
 */
final class RlsCatalog
{
    /** Salida de `pg_get_expr` para el predicado de ADR-002 §3. */
    public const EXPECTED_PREDICATE = '(organization_id = app.current_organization_id())';

    public const POLICY = 'organization_isolation';

    /**
     * @param  list<string>|null  $only  Si se indica, solo estas tablas (REQ-CORE-035: la sonda creada con el ayudante).
     * @return array{rls: list<string>, partitions: list<string>, unique: list<string>, foreign_keys: list<string>, organization_fk: list<string>, fk_index: list<string>, shared: list<string>, views: list<string>, security_definer: list<string>}
     */
    public static function violations(?string $connection = null, ?array $only = null): array
    {
        $db = DB::connection($connection);
        $sharedTables = array_keys((array) config('organizations.shared_tables'));
        $allowedDefiners = (array) config('organizations.security_definer_functions');

        $result = ['rls' => [], 'partitions' => [], 'unique' => [], 'foreign_keys' => [], 'organization_fk' => [], 'fk_index' => [], 'shared' => [], 'views' => [], 'security_definer' => []];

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

            if ($isOrg && $isShared) {
                if ($inScope) {
                    $result['shared'][] = "{$name}: es compartida pero lleva organization_id (nombre reservado a la columna de propiedad)";
                }

                continue;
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
            if (! $table->relrowsecurity) {
                $result[$bucket][] = "{$name}: sin ENABLE ROW LEVEL SECURITY";
            }
            if (! $table->relforcerowsecurity) {
                $result[$bucket][] = "{$name}: sin FORCE ROW LEVEL SECURITY";
            }

            $policies = $db->select(<<<'SQL'
                select polname, polcmd, polpermissive, polroles::text as polroles,
                       pg_get_expr(polqual, polrelid) as qual, pg_get_expr(polwithcheck, polrelid) as wcheck
                from pg_policy where polrelid = ?
                SQL, [$oid]);
            if (count($policies) !== 1) {
                $result[$bucket][] = "{$name}: debe tener exactamente una política y tiene ".count($policies);
            }
            foreach ($policies as $policy) {
                if ($policy->polname !== self::POLICY || $policy->polcmd !== '*' || ! $policy->polpermissive || $policy->polroles !== '{0}') {
                    $result[$bucket][] = "{$name}: la política {$policy->polname} no es la política única «".self::POLICY.'» (ALL, permisiva, PUBLIC)';
                }
                if ($policy->qual !== self::EXPECTED_PREDICATE) {
                    $result[$bucket][] = "{$name}: USING no es el predicado exacto: ".($policy->qual ?? 'NULL');
                }
                if ($policy->wcheck !== self::EXPECTED_PREDICATE) {
                    $result[$bucket][] = "{$name}: WITH CHECK no es el predicado exacto: ".($policy->wcheck ?? 'NULL');
                }
            }

            if ($table->relispartition) {
                continue;
            }

            // Unicidad compuesta (organization_id, id): destino de las claves foráneas compuestas.
            $unique = $db->select(<<<'SQL'
                select 1 from pg_index
                where indrelid = ? and indisunique and indpred is null and indnatts = 2 and indkey::text = ?
                SQL, [$oid, $table->org_attnum.' '.$table->id_attnum]);
            if ($unique === [] || $table->id_attnum === null) {
                $result['unique'][] = "{$name}: sin UNIQUE (organization_id, id)";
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
}
