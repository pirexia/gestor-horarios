<?php

use App\Support\Audit\Auditable;
use App\Support\Audit\AuditRegistry;
use Illuminate\Support\Facades\DB;

// Paso 0.9 · INV-003 · Mapa de cobertura: toda tabla de organización dice cómo se audita (INV-015). REQ-CORE-058; spec 0.9
// §5.9 y DEC-118; ADR-004 §12. El mapa vive en config/audit.php.

const COVERAGE_VIAS = ['modelo', 'explicita', 'plataforma', 'pendiente'];

/** @return list<string> tablas de organización (y la raíz), sin particiones, sondas ni el propio rastro */
function organizationTables(): array
{
    return array_values(array_filter(
        array_column(DB::select(<<<'SQL'
            select c.relname from pg_class c
            join pg_namespace n on n.oid = c.relnamespace and n.nspname = 'public'
            where c.relkind in ('r', 'p') and not c.relispartition
              and (c.relname = 'organizations' or exists (
                  select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'organization_id' and not a.attisdropped))
            order by c.relname
            SQL), 'relname'),
        fn (string $table) => $table !== 'audit_logs' && ! str_starts_with($table, 'probe_'),
    ));
}

/** @return list<string> privilegios de escritura efectivos de un rol sobre una tabla, ordenados */
function writePrivileges(string $role, string $table): array
{
    $privileges = [];
    foreach (['INSERT', 'UPDATE', 'DELETE'] as $privilege) {
        if (DB::selectOne('select has_table_privilege(?, ?, ?) as ok', [$role, $table, $privilege])->ok) {
            $privileges[] = $privilege;

            continue;
        }
        if ($privilege !== 'DELETE') {
            foreach (DB::select(
                'select attname from pg_attribute where attrelid = ?::regclass and attnum > 0 and not attisdropped and has_column_privilege(?, attrelid, attnum, ?)',
                [$table, $role, $privilege],
            ) as $column) {
                $privileges[] = "{$privilege}:{$column->attname}";
            }
        }
    }
    sort($privileges);

    return $privileges;
}

/**
 * (a) a (c): cada tabla tiene entrada con vías reconocidas, y lo que hoy se puede escribir está cubierto.
 *
 * @param  array<string, array<string, mixed>>  $coverage
 * @param  list<string>  $tables
 * @return list<string>
 */
function coverageViolations(array $coverage, array $tables): array
{
    $registry = app(AuditRegistry::class);
    $violations = [];
    foreach ($tables as $table) {
        $entry = $coverage[$table] ?? null;
        if ($entry === null || $entry === [] || array_diff(array_keys($entry), COVERAGE_VIAS) !== []) {
            $violations[] = "{$table}: sin entrada o con una vía desconocida";

            continue;
        }
        if ($registry->aliasForTable($table) === null) {
            $violations[] = "{$table}: sin alias";
        }
        if (isset($entry['modelo'])) {
            $model = $entry['modelo'];
            if (! class_exists($model) || ! is_subclass_of($model, Auditable::class) || (new $model)->getTable() !== $table) {
                $violations[] = "{$table}: el modelo declarado no es un Auditable de la tabla";
            }
        }

        $app = writePrivileges('horarios_app', $table);
        if (! isset($entry['modelo']) && ! isset($entry['explicita'])) {
            $declared = $entry['pendiente']['privileges']['horarios_app'] ?? [];
            sort($declared);
            if ($declared !== $app) {
                $violations[] = "{$table}: privilegios de horarios_app distintos de los declarados como pendientes";
            }
            if (isset($entry['pendiente']) && ($entry['pendiente']['step'] ?? '') === '') {
                $violations[] = "{$table}: pendiente sin paso";
            }
        }
        if (writePrivileges('horarios_platform', $table) !== [] && ! isset($entry['plataforma'])) {
            $violations[] = "{$table}: la plataforma escribe y no hay vía plataforma";
        }
    }
    foreach (array_diff(array_keys($coverage), $tables) as $table) {
        $violations[] = "{$table}: entrada de una tabla que no existe";
    }

    return $violations;
}

/**
 * (d): escritores en el código. Un modelo de app/ exige la vía `modelo`; en app/Support, cada fichero que escribe una tabla
 * `pendiente` sin otra vía tiene que estar en su lista cerrada de escritores sin auditar; y todo nombre de tabla entre
 * comillas está clasificado.
 *
 * @param  array<string, array<string, mixed>>  $coverage
 * @param  array<string, list<string>>  $supportFiles  fichero => tablas que escribe
 * @param  array<string, list<string>>  $literals  fichero => tablas que nombra sin escribirlas
 * @param  array<string, string>  $sources  fichero => código de app/Support
 * @return list<string>
 */
function writerViolations(array $coverage, array $supportFiles, array $literals, array $sources): array
{
    $violations = [];
    foreach ($supportFiles as $file => $tables) {
        foreach (array_diff($tables, ['audit_logs']) as $table) {
            $entry = $coverage[$table] ?? [];
            if (in_array($file, $entry['explicita'] ?? [], true)) {
                continue;
            }
            if (! in_array($file, $entry['pendiente']['unaudited_writers'] ?? [], true)) {
                $violations[] = "{$file} escribe {$table} sin auditar";
            }
        }
    }
    foreach ($sources as $file => $source) {
        foreach (array_keys($coverage) as $table) {
            if (preg_match('/[\'"]'.$table.'[\'"]/', $source) === 1
                && ! in_array($table, [...($supportFiles[$file] ?? []), ...($literals[$file] ?? [])], true)) {
                $violations[] = "{$file} nombra {$table} sin estar clasificado";
            }
        }
    }

    return $violations;
}

/** @return array<string, string> ficheros PHP de app/Support (ruta relativa => código) */
function supportSources(): array
{
    $sources = [];
    foreach (phpFilesUnder(base_path('app/Support')) as $file) {
        $sources[str_replace(base_path().'/', '', $file)] = (string) file_get_contents($file);
    }

    return $sources;
}

it('REQ-CORE-058 · INV-003 · toda tabla de organización (y la raíz) tiene entrada, alias y sus escrituras de hoy cubiertas', function () {
    $tables = organizationTables();

    expect($tables)->toContain('organizations', 'users', 'role_permissions', 'module_subscriptions', 'audit_probe_items')
        ->and(coverageViolations(app(AuditRegistry::class)->coverage(), $tables))->toBe([]);
});

it('REQ-CORE-058 · el detector falla con una tabla sin entrada, un privilegio de más o la plataforma sin vía (control)', function () {
    $coverage = app(AuditRegistry::class)->coverage();
    $tables = organizationTables();

    $missing = $coverage;
    unset($missing['people']);
    $stale = $coverage;
    $stale['branches']['pendiente']['privileges']['horarios_app'] = ['INSERT'];
    $noPlatform = $coverage;
    unset($noPlatform['module_subscriptions']['plataforma']);

    expect(coverageViolations($missing, $tables))->toHaveCount(1)
        ->and(coverageViolations($stale, $tables))->toHaveCount(1)
        ->and(coverageViolations($noPlatform, $tables))->toHaveCount(1)
        ->and(coverageViolations($coverage + ['fantasma' => ['pendiente' => []]], $tables))->toHaveCount(1);
});

it('REQ-CORE-058 · ningún código de app/ escribe sin auditar fuera de lo declarado', function () {
    $coverage = app(AuditRegistry::class)->coverage();

    expect(writerViolations($coverage, config('audit.support_files'), config('audit.support_literals'), supportSources()))->toBe([]);

    // La excepción transitoria es exactamente esta (REQ-CORE-094, entrega 3): no crece sin revisión.
    $unaudited = array_filter(array_map(fn (array $entry) => $entry['pendiente']['unaudited_writers'] ?? [], $coverage));
    expect($unaudited)->toBe(['role_permissions' => ['app/Support/Console/SyncRoleTemplates.php']]);

    // Un modelo de app/ es un escritor: su tabla necesita la vía `modelo`.
    foreach (eloquentModelsIn(phpFilesUnder(base_path('app'))) as $model) {
        expect($coverage[(new $model)->getTable()]['modelo'] ?? null)->toBe($model);
    }

    // La variante sin modelo del registrador solo la usan los escritores `explicita` declarados.
    $declared = array_merge([], ...array_values(array_map(fn (array $entry) => $entry['explicita'] ?? [], $coverage)));
    $callers = filesMatching(phpFilesUnder(base_path('app')), '/->\s*recordExplicit\s*\(/');
    expect(array_values(array_diff($callers, $declared)))->toBe([]);
});

it('REQ-CORE-058 · un escritor nuevo de users en app/Support se detecta (control)', function () {
    $sources = supportSources() + ['app/Support/Malo.php' => "<?php DB::table('users')->insert([]);"];
    $coverage = app(AuditRegistry::class)->coverage();

    expect(writerViolations($coverage, config('audit.support_files'), config('audit.support_literals'), $sources))
        ->toBe(['app/Support/Malo.php nombra users sin estar clasificado'])
        ->and(writerViolations($coverage, ['app/Support/Malo.php' => ['users']], [], []))
        ->toBe(['app/Support/Malo.php escribe users sin auditar']);
});

it('REQ-CORE-058 · cada tabla auditada por modelo o explícitamente tiene un test que cita INV-003 y su nombre', function () {
    $tests = array_map(fn (string $file) => (string) file_get_contents($file), array_filter(
        phpFilesUnder(base_path('tests/Feature')),
        fn (string $file) => $file !== __FILE__,
    ));

    foreach (app(AuditRegistry::class)->coverage() as $table => $entry) {
        if (! isset($entry['modelo']) && ! isset($entry['explicita'])) {
            continue;
        }
        $citing = array_filter($tests, fn (string $source) => str_contains($source, 'INV-003') && preg_match('/\b'.$table.'\b/', $source) === 1);

        expect($citing)->not->toBe([], $table);
    }
});
