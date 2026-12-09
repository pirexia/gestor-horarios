<?php

use App\Support\Audit\Auditable;
use App\Support\Audit\AuditRegistry;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProbeData;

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
 * REQ-CORE-058 (e) para la plataforma (entrega 3, DEC-111 y DEC-118): toda tabla que NO es de organización y en la que
 * `horarios_platform` puede escribir figura en `platform_tables` con EXACTAMENTE esos privilegios (las de colas y el propio
 * rastro `platform_audit_logs`); y ninguna de ellas la escribe la aplicación si es el rastro.
 *
 * @param  array<string, array<string, mixed>>  $platformTables
 * @return list<string>
 */
function platformTableViolations(array $platformTables): array
{
    $orgTables = organizationTables();
    $tables = array_column(DB::select(<<<'SQL'
        select c.relname from pg_class c join pg_namespace n on n.oid = c.relnamespace and n.nspname = 'public'
        where c.relkind in ('r', 'p') and not c.relispartition order by c.relname
        SQL), 'relname');

    $violations = [];
    foreach ($tables as $table) {
        // Las de organización (y sus particiones) las cubre `coverageViolations`; las sondas solo existen en tests.
        if (in_array($table, [...$orgTables, 'audit_logs'], true) || str_starts_with($table, 'probe_') || str_starts_with($table, 'audit_probe_')) {
            continue;
        }
        $actual = writePrivileges('horarios_platform', $table);
        $declared = $platformTables[$table]['privileges']['horarios_platform'] ?? [];
        sort($declared);
        if ($actual !== $declared) {
            $violations[] = "{$table}: privilegios de escritura de horarios_platform [".implode(', ', $actual).'] distintos de los declarados ['.implode(', ', $declared).']';
        }
    }
    foreach (array_diff(array_keys($platformTables), $tables) as $table) {
        $violations[] = "{$table}: entrada de plataforma de una tabla que no existe";
    }
    if (writePrivileges('horarios_app', 'platform_audit_logs') !== []) {
        $violations[] = 'platform_audit_logs: la aplicación puede escribir el rastro de plataforma';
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

it('REQ-CORE-058 · INV-003 · la plataforma solo escribe en las tablas compartidas declaradas (colas y el rastro de plataforma), con exactamente esos privilegios', function () {
    $platformTables = config('audit.platform_tables');

    expect(platformTableViolations($platformTables))->toBe([])
        ->and(array_keys($platformTables))->toBe(['platform_audit_logs', 'jobs', 'failed_jobs', 'job_batches']);
});

it('REQ-CORE-058 · el detector de la plataforma falla con un GRANT de más, con una tabla compartida sin vía y con la aplicación escribiendo el rastro (control)', function (string $grant, string $needle) {
    ProbeData::ownerSandbox(function () use ($grant, $needle) {
        DB::statement($grant);

        expect(implode(' ', platformTableViolations(config('audit.platform_tables'))))->toContain($needle);
    });
})->with([
    'UPDATE sobre una tabla compartida sin vía' => ['grant update on modules to horarios_platform', 'modules: privilegios de escritura de horarios_platform'],
    'UPDATE por columna sobre una de catálogo' => ['grant update (name_key) on modules to horarios_platform', 'modules:'],
    'DELETE sobre el rastro de plataforma' => ['grant delete on platform_audit_logs to horarios_platform', 'platform_audit_logs: privilegios de escritura'],
    'INSERT de id en el rastro' => ['grant insert (id) on platform_audit_logs to horarios_platform', 'platform_audit_logs: privilegios de escritura'],
    'INSERT de más sobre una tabla de colas' => ['grant insert on jobs to horarios_platform', 'jobs: privilegios de escritura'],
    'la aplicación inserta en el rastro' => ['grant insert (event) on platform_audit_logs to horarios_app', 'la aplicación puede escribir el rastro de plataforma'],
]);

it('REQ-CORE-058 · UPDATE a horarios_platform sobre una tabla de organización sin vía plataforma se detecta (control)', function () {
    ProbeData::ownerSandbox(function () {
        DB::statement('grant update (given_name) on people to horarios_platform');   // `people` solo es `pendiente`: sin vía `plataforma`
        $coverage = app(AuditRegistry::class)->coverage();

        expect(coverageViolations($coverage, organizationTables()))->toContain('people: la plataforma escribe y no hay vía plataforma');
    });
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
