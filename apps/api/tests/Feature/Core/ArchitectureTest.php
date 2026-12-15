<?php

use App\Http\Controllers\HealthController;
use App\Support\Organization\BelongsToOrganization;
use App\Support\Organization\OrganizationBuilder;
use App\Support\Organization\OrganizationModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;
use Tests\Fixtures\Modules\Zfix\Domain\Models\FixtureThing;

// Paso 0.7 · Reglas de código del aislamiento (ADR-002 §5 y T-17). Spec §11.2 y §11.10: REQ-CORE-055 (DEC-45 A).
//
// Alcance del 0.7: `app/Modules/**`, los modelos de sonda y los módulos de prueba (`tests/Fixtures/Modules`).
// Los ayudantes de recorrido de ficheros están en tests/Pest.php (los comparten los tests de auditoría).

/** Rutas de código de módulo cubiertas por la regla: `app/Modules` y los módulos de fixture, con el dorado ZFIX del generador (0.10). */
function moduleCodeFiles(): array
{
    return phpFilesUnder(base_path('app/Modules'), base_path('tests/Fixtures/Modules'));
}

/**
 * Ficheros donde puede haber modelos Eloquent de negocio: TODO `app/` salvo `app/Support` (el núcleo; ahí solo vive el
 * modelo base abstracto), los módulos de prueba y los modelos de sonda.
 *
 * @return list<string>
 */
function modelCandidateFiles(): array
{
    return array_values(array_filter(
        phpFilesUnder(base_path('app'), base_path('tests/Fixtures/Modules'), base_path('tests/Fixtures/Models')),
        fn (string $file) => ! str_starts_with($file, base_path('app/Support').'/'),
    ));
}

it('REQ-CORE-055 · todo modelo de organización extiende el modelo base y oculta id y organization_id (T-17)', function () {
    $models = eloquentModelsIn(modelCandidateFiles());

    expect($models)->not->toBe([]);   // no es un verde vacío: las sondas existen
    foreach ($models as $model) {
        expect(is_subclass_of($model, OrganizationModel::class))->toBeTrue("{$model} debe extender OrganizationModel");
        expect((new $model)->getHidden())->toContain('id', 'organization_id');   // sec#6: nunca se serializan
    }
});

/**
 * Código de la aplicación sometido a T-17: TODO `app/` salvo `app/Support` (el núcleo, que implementa el aislamiento) y los
 * módulos de prueba. Lista cerrada de excepciones por fichero y construcción (T17_ALLOWLIST).
 *
 * @return list<string>
 */
function t17Files(): array
{
    $files = array_filter(
        phpFilesUnder(base_path('app'), base_path('tests/Fixtures/Modules')),
        fn (string $file) => ! str_starts_with($file, base_path('app/Support').'/'),
    );

    return array_values($files);
}

/**
 * Excepciones aprobadas: fichero => construcciones permitidas SOLO ahí. Lista cerrada y VACÍA (DEC-28, REQ-CORE-055):
 * la consulta de `GET /api/health` vive en `app/Support/Database/DatabasePing`. Ampliarla exige aprobación del usuario.
 */
const T17_ALLOWLIST = [];

/**
 * Ficheros de `app/Support` que contienen (aunque sea en un comentario) construcciones prohibidas fuera de él, y por qué
 * pueden: el núcleo implementa el aislamiento (modelo base, constructor, scope, esquema con RLS), la auditoría (registrador y
 * guarda del constructor, ADR-004), la conexión de plataforma y su guarda, las colas por organización y el ping de salud.
 * Lista exacta y ordenada. Cada fichero está además clasificado en `config/audit.php` (REQ-CORE-058).
 */
const T17_SUPPORT_EXPECTED = [
    'app/Support/Audit/AuditRecorder.php',
    'app/Support/Audit/GuardsAuditedWrites.php',
    'app/Support/Audit/PlatformAuditRecorder.php',
    'app/Support/Console/PurgeOrganizationQueue.php',
    'app/Support/Console/SyncRoleTemplates.php',
    'app/Support/Database/DatabasePing.php',
    'app/Support/Database/OrganizationSchema.php',
    'app/Support/Database/PlatformConnectionForbidden.php',
    'app/Support/Database/PlatformConnectionGuard.php',
    'app/Support/Database/PostgresServerVersion.php',
    'app/Support/Health/RedisPing.php',
    'app/Support/Organization/BelongsToOrganization.php',
    'app/Support/Organization/Cache/OrganizationCacheGuard.php',
    'app/Support/Organization/DatabaseActiveOrganizations.php',
    'app/Support/Organization/DatabaseOrganizationResolver.php',
    'app/Support/Organization/OrganizationBuilder.php',
    'app/Support/Organization/OrganizationScope.php',
    'app/Support/Organization/PlatformActiveOrganizations.php',
    'app/Support/Queue/Failed/SanitizingFailedJobProvider.php',
    'app/Support/Queue/OrganizationQueue.php',
];

/*
 * Las construcciones siguientes salen del análisis de seguridad del constructor de organización (`OrganizationBuilder`):
 * o se saltan `applyScopes()`/`toBase()` (getQuery, getBaseQuery, forceDelete de Laravel, DB::, app('db'),
 * getConnection()->table) o lo frena SOLO la RLS (insert/upsert/updateOrInsert/insertOrIgnore masivos, updateFrom,
 * truncate, pivotes sin modelo: attach, detach, sync...). Fuera de `app/Support` quedan prohibidas hasta que un módulo
 * las necesite CON su test de aislamiento (y entonces se aprueba una entrada de T17_ALLOWLIST). `app/Support` (el núcleo
 * que implementa el aislamiento) es la única excepción: `t17Files()` lo excluye entero, y ahí viven el constructor, el
 * modelo base y la conexión de plataforma. No se prohíbe `insert(` genérico: lo usa el propio modelo al crear y no se
 * distingue por texto de `Model::create()`; lo cubre la RLS (BuilderGapsRlsTest).
 */

/** Construcciones que se saltan el scope o la conexión de aplicación (T-17, sec#4): cada una con su nombre. */
const T17_FORBIDDEN = [
    'withoutGlobalScope(s)' => '/withoutGlobalScopes?\s*\(/',
    'newQueryWithoutScope(s)' => '/newQueryWithoutScopes?\s*\(/',
    'newQueryWithoutRelationships' => '/newQueryWithoutRelationships\s*\(/',
    'DB::table/select/statement/unprepared/raw/insert/update/delete' => '/\bDB\s*::\s*(table|select|selectOne|selectResultSets|cursor|scalar|statement|unprepared|raw|insert|update|delete|affectingStatement|connection|unprepared)\s*\(/',
    'consulta cruda (*Raw)' => '/->\s*(where|orWhere|select|orderBy|having|groupBy|from|join)Raw\s*\(/i',
    'getQuery/getBaseQuery (query builder base, sin predicado de organización)' => '/->\s*(getQuery|getBaseQuery)\s*\(/',
    'forceDelete (fuera de app/Support)' => '/forceDelete\s*\(/',
    'withoutGlobalScopesExcept' => '/withoutGlobalScopesExcept\s*\(/',
    'newEloquentBuilder/UseEloquentBuilder (otro constructor Eloquent)' => '/newEloquentBuilder|UseEloquentBuilder/',
    '\\DB:: con barra inicial, app(\'db\') o getConnection()->table/select' => '/\\DB\s*::|app\(\s*[\'"]db[\'"]\s*\)|->\s*getConnection\s*\(\s*\)\s*->\s*(table|select|statement|unprepared|insert|update|delete)\s*\(/',
    'operación masiva o sin modelo que solo frena la RLS (updateOrInsert, updateFrom, truncate, insertOrIgnore, upsert)' => '/->\s*(updateOrInsert|updateFrom|truncate|insertOrIgnore|insertUsing|upsert)\s*\(/',
    'pivote sin modelo (attach, detach, sync, syncWithoutDetaching, toggle, updateExistingPivot)' => '/->\s*(attach|detach|sync|syncWithoutDetaching|toggle|updateExistingPivot)\s*\(/',
    'subconsulta o unión que el constructor de organización no agrupa (union, unionAll, fromSub, havingRaw)' => '/->\s*(union|unionAll|fromSub|havingRaw)\s*\(/',
    'conexión inyectada o resuelta por otra vía (resolve(\'db\'), app()->make(\'db\'), ConnectionResolverInterface, DatabaseManager, ConnectionInterface)' => '/resolve\(\s*[\'"]db[\'"]|app\(\s*\)\s*->\s*make\(\s*[\'"]db[\'"]|ConnectionResolverInterface|DatabaseManager|ConnectionInterface/',
    'caché sin aislar por convención (Cache::store/driver/flush, Redis::, cache()->store, cache:clear)' => '/\bCache\s*::\s*(store|driver|flush|extend|purge|forgetDriver)\s*\(|\bRedis\s*::|(\bcache\s*\(\s*\)|app\(\s*[\'"]cache[\'"]\s*\)|resolve\(\s*[\'"]cache[\'"]\s*\))\s*->\s*(store|driver|flush)\s*\(|[\'"](cache|optimize):clear[\'"]/',
    'conexión pgsql_platform, pgsql_owner o pgsql_resolver' => '/pgsql_(platform|owner|resolver)/',
    'conexión propia o configuración de database (connectUsing, Config::set/config([\'database…]))' => '/connectUsing\s*\(|Config::set\(\s*[\'"]database|config\(\s*\[\s*[\'"]database|config\(\)->set\(\s*[\'"]database/',
    // Paso 0.9 · vías que escribirían sin auditoría (REQ-CORE-088; spec 0.9 DEC-99; ADR-004 §5, Q-02; issue #94). La guarda
    // en ejecución del constructor las rechaza además sobre un modelo auditable; esto las ve al revisar el código.
    'escritura silenciosa o sin eventos (*Quietly, withoutEvents, unsetEventDispatcher, flushEventListeners)' => '/(saveQuietly|updateQuietly|deleteQuietly|forceDeleteQuietly|restoreQuietly|withoutEvents|unsetEventDispatcher|flushEventListeners)\b|getEventDispatcher\s*\(\s*\)\s*->\s*forget/',
    'toBase (query builder base)' => '/\btoBase\s*\(/',
    'setKeysForSaveQuery o setEventDispatcher' => '/\b(setKeysForSaveQuery|setEventDispatcher)\b/',
    'touch con columnas' => '/(->|::)\s*touch\s*\(\s*[^)\s]/',
    'incrementEach/decrementEach' => '/\b(incrementEach|decrementEach)\s*\(/',
    // Paso 0.9 · issue #99 (REQ-CORE-092): el «no encontrado» va por PublicIdResolver; estos métodos lanzan ModelNotFoundException.
    '*OrFail (firstOrFail, findOrFail...) y sole: usar PublicIdResolver' => '/(->|::)\s*\w*OrFail\s*\(|->\s*(sole|soleValue)\s*\(/',
    'Event::fake en el código de la aplicación' => '/\bEvent\s*::\s*fake/',
];

/** @return array<string, list<string>> construcción prohibida => ficheros que la contienen */
function t17Violations(array $files): array
{
    $result = [];
    foreach (T17_FORBIDDEN as $name => $pattern) {
        // Sin distinguir mayúsculas: PHP no las distingue en nombres de método ni de clase (`db::table(` es `DB::table(`).
        $result[$name] = array_values(array_filter(
            filesMatching($files, str_ends_with($pattern, '/') ? $pattern.'i' : $pattern),
            fn (string $file) => ! in_array($name, T17_ALLOWLIST[$file] ?? [], true),
        ));
    }

    return $result;
}

it('REQ-CORE-055 · el código de la aplicación fuera de app/Support no se salta el scope ni la conexión (T-17) y la lista blanca está vacía (DEC-28)', function () {
    $files = array_map(fn (string $f) => str_replace(base_path().'/', '', $f), t17Files());
    expect($files)->toContain('app/Providers/AppServiceProvider.php')                     // el alcance es todo app/, no solo Modules
        ->and($files)->not->toContain('app/Support/Organization/OrganizationScope.php');   // y app/Support queda fuera

    expect(array_filter(t17Violations(t17Files())))->toBe([])
        ->and(T17_ALLOWLIST)->toBe([]);   // DEC-28: sin excepciones; el HealthController ya no consulta la base de datos
});

it('REQ-CORE-055 · el detector de T-17 detecta cada uso prohibido (control del propio test)', function (string $name, string $code) {
    $dir = sys_get_temp_dir().'/t17-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/Malo.php', '<?php '.$code);

    try {
        expect(t17Violations(phpFilesUnder($dir))[$name])->toHaveCount(1);
    } finally {
        array_map('unlink', glob($dir.'/*.php'));
        rmdir($dir);
    }
})->with([
    ['*OrFail (firstOrFail, findOrFail...) y sole: usar PublicIdResolver', 'Item::query()->where("a", 1)->firstOrFail();'],
    ['*OrFail (firstOrFail, findOrFail...) y sole: usar PublicIdResolver', 'Item::findOrFail(1);'],
    ['*OrFail (firstOrFail, findOrFail...) y sole: usar PublicIdResolver', '$q->sole();'],
    ['withoutGlobalScope(s)', 'Model::query()->withoutGlobalScope(OrganizationScope::class);'],
    ['withoutGlobalScope(s)', 'Model::withoutGlobalScopes()->get();'],
    ['newQueryWithoutScope(s)', '$m->newQueryWithoutScopes();'],
    ['newQueryWithoutScope(s)', '$m->newQueryWithoutScope(X::class);'],
    ['DB::table/select/statement/unprepared/raw/insert/update/delete', "DB::table('t')->get();"],
    ['DB::table/select/statement/unprepared/raw/insert/update/delete', "DB::select('select 1');"],
    ['DB::table/select/statement/unprepared/raw/insert/update/delete', "DB::statement('x');"],
    ['DB::table/select/statement/unprepared/raw/insert/update/delete', "DB::unprepared('x');"],
    ['consulta cruda (*Raw)', "\$q->whereRaw('1=1');"],
    ['consulta cruda (*Raw)', "\$q->selectRaw('1');"],
    ['getQuery/getBaseQuery (query builder base, sin predicado de organización)', '$q->getQuery()->delete();'],
    ['getQuery/getBaseQuery (query builder base, sin predicado de organización)', '$q->getBaseQuery();'],
    ['forceDelete (fuera de app/Support)', '$q->forceDelete();'],
    ['forceDelete (fuera de app/Support)', '$model->forceDelete();'],
    ['withoutGlobalScopesExcept', '$q->withoutGlobalScopesExcept([X::class]);'],
    ['newEloquentBuilder/UseEloquentBuilder (otro constructor Eloquent)', 'public function newEloquentBuilder($q) {}'],
    ['newEloquentBuilder/UseEloquentBuilder (otro constructor Eloquent)', '#[UseEloquentBuilder(X::class)] class M {}'],
    ['\\DB:: con barra inicial, app(\'db\') o getConnection()->table/select', "\\DB::table('t');"],
    ['\\DB:: con barra inicial, app(\'db\') o getConnection()->table/select', "app('db')->table('t');"],
    ['\\DB:: con barra inicial, app(\'db\') o getConnection()->table/select', "\$q->getConnection()->table('t');"],
    ['operación masiva o sin modelo que solo frena la RLS (updateOrInsert, updateFrom, truncate, insertOrIgnore, upsert)', '$q->updateOrInsert([], []);'],
    ['operación masiva o sin modelo que solo frena la RLS (updateOrInsert, updateFrom, truncate, insertOrIgnore, upsert)', '$q->updateFrom([]);'],
    ['operación masiva o sin modelo que solo frena la RLS (updateOrInsert, updateFrom, truncate, insertOrIgnore, upsert)', '$q->truncate();'],
    ['operación masiva o sin modelo que solo frena la RLS (updateOrInsert, updateFrom, truncate, insertOrIgnore, upsert)', '$q->insertOrIgnore([]);'],
    ['operación masiva o sin modelo que solo frena la RLS (updateOrInsert, updateFrom, truncate, insertOrIgnore, upsert)', '$q->upsert([], []);'],
    ['pivote sin modelo (attach, detach, sync, syncWithoutDetaching, toggle, updateExistingPivot)', '$p->roles()->attach(1);'],
    ['pivote sin modelo (attach, detach, sync, syncWithoutDetaching, toggle, updateExistingPivot)', '$p->roles()->sync([1]);'],
    ['DB::table/select/statement/unprepared/raw/insert/update/delete', "db::table('t')->get();"],
    ['DB::table/select/statement/unprepared/raw/insert/update/delete', "DB ::  select('select 1');"],
    ['DB::table/select/statement/unprepared/raw/insert/update/delete', "DB  ::unprepared('x');"],
    ['subconsulta o unión que el constructor de organización no agrupa (union, unionAll, fromSub, havingRaw)', '$q->union($other);'],
    ['subconsulta o unión que el constructor de organización no agrupa (union, unionAll, fromSub, havingRaw)', '$q->unionAll($other);'],
    ['subconsulta o unión que el constructor de organización no agrupa (union, unionAll, fromSub, havingRaw)', '$q->fromSub($other, "x");'],
    ['subconsulta o unión que el constructor de organización no agrupa (union, unionAll, fromSub, havingRaw)', '$q->havingRaw("1=1");'],
    ['conexión inyectada o resuelta por otra vía (resolve(\'db\'), app()->make(\'db\'), ConnectionResolverInterface, DatabaseManager, ConnectionInterface)', "resolve('db')->table('t');"],
    ['conexión inyectada o resuelta por otra vía (resolve(\'db\'), app()->make(\'db\'), ConnectionResolverInterface, DatabaseManager, ConnectionInterface)', "app()->make('db');"],
    ['conexión inyectada o resuelta por otra vía (resolve(\'db\'), app()->make(\'db\'), ConnectionResolverInterface, DatabaseManager, ConnectionInterface)', 'public function __construct(DatabaseManager $db) {}'],
    ['conexión inyectada o resuelta por otra vía (resolve(\'db\'), app()->make(\'db\'), ConnectionResolverInterface, DatabaseManager, ConnectionInterface)', 'public function __construct(ConnectionInterface $c) {}'],
    ['conexión inyectada o resuelta por otra vía (resolve(\'db\'), app()->make(\'db\'), ConnectionResolverInterface, DatabaseManager, ConnectionInterface)', 'use Illuminate\\Database\\ConnectionResolverInterface;'],
    ['caché sin aislar por convención (Cache::store/driver/flush, Redis::, cache()->store, cache:clear)', "Cache::store('file')->put('k', 1);"],
    ['caché sin aislar por convención (Cache::store/driver/flush, Redis::, cache()->store, cache:clear)', "Cache::driver('redis');"],
    ['caché sin aislar por convención (Cache::store/driver/flush, Redis::, cache()->store, cache:clear)', 'Cache::flush();'],
    ['caché sin aislar por convención (Cache::store/driver/flush, Redis::, cache()->store, cache:clear)', "cache::store('x')->flush();"],
    ['caché sin aislar por convención (Cache::store/driver/flush, Redis::, cache()->store, cache:clear)', 'Cache :: flush();'],
    ['caché sin aislar por convención (Cache::store/driver/flush, Redis::, cache()->store, cache:clear)', "Redis::connection('cache')->flushdb();"],
    ['caché sin aislar por convención (Cache::store/driver/flush, Redis::, cache()->store, cache:clear)', "REDIS::get('k');"],
    ['caché sin aislar por convención (Cache::store/driver/flush, Redis::, cache()->store, cache:clear)', "cache()->store('file');"],
    ['caché sin aislar por convención (Cache::store/driver/flush, Redis::, cache()->store, cache:clear)', "app('cache')->flush();"],
    ['caché sin aislar por convención (Cache::store/driver/flush, Redis::, cache()->store, cache:clear)', "Artisan::call('cache:clear');"],
    ['caché sin aislar por convención (Cache::store/driver/flush, Redis::, cache()->store, cache:clear)', "\$this->call('optimize:clear');"],
    ['conexión pgsql_platform, pgsql_owner o pgsql_resolver', "DB::connection('pgsql_platform');"],
    ['conexión pgsql_platform, pgsql_owner o pgsql_resolver', "config('database.connections.pgsql_owner');"],
    ['conexión pgsql_platform, pgsql_owner o pgsql_resolver', "DB::connection('pgsql_resolver');"],
    ['conexión propia o configuración de database (connectUsing, Config::set/config([\'database…]))', "DB::connectUsing('x', []);"],
    ['conexión propia o configuración de database (connectUsing, Config::set/config([\'database…]))', "Config::set('database.default', 'x');"],
    ['conexión propia o configuración de database (connectUsing, Config::set/config([\'database…]))', "config(['database.default' => 'x']);"],
    ['conexión propia o configuración de database (connectUsing, Config::set/config([\'database…]))', "config()->set('database.connections.x', []);"],
    // REQ-CORE-088
    ['escritura silenciosa o sin eventos (*Quietly, withoutEvents, unsetEventDispatcher, flushEventListeners)', '$m->saveQuietly();'],
    ['escritura silenciosa o sin eventos (*Quietly, withoutEvents, unsetEventDispatcher, flushEventListeners)', '$m->updateQuietly([]);'],
    ['escritura silenciosa o sin eventos (*Quietly, withoutEvents, unsetEventDispatcher, flushEventListeners)', '$m->deleteQuietly();'],
    ['escritura silenciosa o sin eventos (*Quietly, withoutEvents, unsetEventDispatcher, flushEventListeners)', '$m->forceDeleteQuietly();'],
    ['escritura silenciosa o sin eventos (*Quietly, withoutEvents, unsetEventDispatcher, flushEventListeners)', '$m->restoreQuietly();'],
    ['escritura silenciosa o sin eventos (*Quietly, withoutEvents, unsetEventDispatcher, flushEventListeners)', 'Model::withoutEvents(fn () => 1);'],
    ['escritura silenciosa o sin eventos (*Quietly, withoutEvents, unsetEventDispatcher, flushEventListeners)', 'Model::unsetEventDispatcher();'],
    ['escritura silenciosa o sin eventos (*Quietly, withoutEvents, unsetEventDispatcher, flushEventListeners)', 'Model::flushEventListeners();'],
    ['escritura silenciosa o sin eventos (*Quietly, withoutEvents, unsetEventDispatcher, flushEventListeners)', 'Model::getEventDispatcher()->forget(\'x\');'],
    ['toBase (query builder base)', 'Model::query()->toBase()->update([]);'],
    ['setKeysForSaveQuery o setEventDispatcher', '$m->setKeysForSaveQuery($q);'],
    ['setKeysForSaveQuery o setEventDispatcher', 'Model::setEventDispatcher($d);'],
    ['touch con columnas', "Model::query()->touch('deleted_at');"],
    ['touch con columnas', '$model->touch($column);'],
    ['incrementEach/decrementEach', '$q->incrementEach(["a" => 1]);'],
    ['incrementEach/decrementEach', '$q->decrementEach(["a" => 1]);'],
    ['Event::fake en el código de la aplicación', 'Event::fake();'],
    ['Event::fake en el código de la aplicación', 'Event::fakeFor(fn () => 1);'],
]);

it('REQ-CORE-050 · nada de app/ referencia clases de tests (Tests\\): lo de la suite lo registra la propia suite', function () {
    $appFiles = phpFilesUnder(base_path('app'), base_path('bootstrap'), base_path('config'), base_path('routes'));
    // DEC-43: routes/ ya no contiene nada de pruebas, así que no hay excepción.
    expect(file_exists(base_path('routes/testing.php')))->toBeFalse();

    expect($appFiles)->not->toBe([])
        ->and(filesMatching($appFiles, '/(?<![\w$])Tests\\\\[A-Za-z]/'))->toBe([]);

    $dir = sys_get_temp_dir().'/t17-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/Malo.php', '<?php use Tests\Fixtures\Foo;');
    try {
        expect(filesMatching(phpFilesUnder($dir), '/(?<![\w$])Tests\\\\[A-Za-z]/'))->toHaveCount(1);   // control positivo
    } finally {
        unlink($dir.'/Malo.php');
        rmdir($dir);
    }
});

it('REQ-CORE-002 · todo modelo de organización (también los de fixtures) usa OrganizationBuilder, declarado en el trait y no en el modelo', function () {
    $models = eloquentModelsIn(modelCandidateFiles());

    expect($models)->not->toBe([]);   // no es un verde vacío: las sondas existen
    foreach ($models as $model) {
        $method = new ReflectionMethod($model, 'newEloquentBuilder');
        expect($method->getDeclaringClass()->getName())->toBeIn([OrganizationModel::class, BelongsToOrganization::class])
            ->and($method->getFileName())->toEndWith('BelongsToOrganization.php')
            ->and((new $model)->newQuery())->toBeInstanceOf(OrganizationBuilder::class)
            ->and((new $model)->newModelQuery())->toBeInstanceOf(OrganizationBuilder::class)
            ->and((new $model)->newQueryWithoutScopes())->toBeInstanceOf(OrganizationBuilder::class);
    }

    // Control positivo: un modelo con su propio constructor Eloquent se detectaría (el método lo declara el modelo).
    $rogue = new class extends OrganizationModel
    {
        public function newEloquentBuilder($query)
        {
            return new Builder($query);
        }
    };
    expect((new ReflectionMethod($rogue, 'newEloquentBuilder'))->getFileName())->not->toEndWith('BelongsToOrganization.php');
});

it('REQ-CORE-002 · el descubrimiento de modelos ve app/Models y app/Modules/<X>/Models (final, abstract) y salta las abstractas; uno sin el modelo base se detecta', function () {
    $root = sys_get_temp_dir().'/models-'.bin2hex(random_bytes(4));
    $suffix = bin2hex(random_bytes(3));
    $files = [
        'app/Models/Good.php' => "<?php\nnamespace Tmp{$suffix}\\Models;\nfinal class Good extends \\App\\Support\\Organization\\OrganizationModel {}",
        'app/Modules/X/Models/Nested.php' => "<?php\nnamespace Tmp{$suffix}\\Modules\\X\\Models;\nclass Nested extends \\App\\Support\\Organization\\OrganizationModel {}",
        'app/Models/Base.php' => "<?php\nnamespace Tmp{$suffix}\\Models;\nabstract class Base extends \\App\\Support\\Organization\\OrganizationModel {}",
        'app/Models/Rogue.php' => "<?php\nnamespace Tmp{$suffix}\\Models;\nfinal class Rogue extends \\Illuminate\\Database\\Eloquent\\Model {}",
    ];
    foreach ($files as $relative => $code) {
        is_dir(dirname($root.'/'.$relative)) || mkdir(dirname($root.'/'.$relative), 0777, true);
        file_put_contents($root.'/'.$relative, $code);
    }

    try {
        foreach (array_keys($files) as $relative) {
            require_once $root.'/'.$relative;
        }

        $found = eloquentModelsIn(phpFilesUnder($root.'/app'));
        sort($found);

        expect($found)->toBe(["Tmp{$suffix}\\Models\\Good", "Tmp{$suffix}\\Models\\Rogue", "Tmp{$suffix}\\Modules\\X\\Models\\Nested"]);   // sin la abstracta

        $withoutBuilder = array_values(array_filter($found, fn (string $c) => ! ((new $c)->newQuery() instanceof OrganizationBuilder)));
        expect($withoutBuilder)->toBe(["Tmp{$suffix}\\Models\\Rogue"]);   // el que no usa el trait se detecta
    } finally {
        foreach (array_reverse(phpFilesUnder($root)) as $file) {
            unlink($file);
        }
        foreach (['app/Models', 'app/Modules/X/Models', 'app/Modules/X', 'app/Modules', 'app'] as $dir) {
            @rmdir($root.'/'.$dir);
        }
        @rmdir($root);
    }
});

it('REQ-CORE-055 · fijar qué ficheros de app/Support contienen construcciones prohibidas: un fichero nuevo con DB:: o getQuery() en Support rompe este test', function () {
    $inSupport = [];
    foreach (t17Violations(phpFilesUnder(base_path('app/Support'))) as $name => $files) {
        foreach ($files as $file) {
            $inSupport[$file][] = $name;
        }
    }
    ksort($inSupport);

    // Lista cerrada: el núcleo que implementa el aislamiento. Añadir un fichero exige aprobación y revisión de seguridad.
    expect(array_keys($inSupport))->toBe(T17_SUPPORT_EXPECTED);

    // Cada uno, además, clasificado como escritor (o no) en el mapa de cobertura de auditoría (REQ-CORE-058; ADR-004 §12).
    expect(array_keys(config('audit.support_files')))->toBe(T17_SUPPORT_EXPECTED);
});

/**
 * Parámetros de acción tipados con un modelo Eloquent (vinculación implícita de ruta), en el código HTTP de `app/` y de los
 * módulos de fixtures (issue #99, REQ-CORE-092): el recurso se resuelve con `PublicIdResolver`; la vinculación implícita
 * correría antes de `ResolveOrganization`.
 *
 * @param  list<class-string>  $classes
 * @return list<string> `Clase::método($parámetro)`
 */
function implicitModelBindings(array $classes): array
{
    $found = [];
    foreach ($classes as $class) {
        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || $method->isStatic() || $method->getDeclaringClass()->getName() !== $class) {
                continue;
            }
            foreach ($method->getParameters() as $parameter) {
                $type = $parameter->getType();
                $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
                foreach ($types as $named) {
                    if ($named instanceof ReflectionNamedType && ! $named->isBuiltin() && is_a($named->getName(), Model::class, true)) {
                        $found[] = "{$class}::{$method->getName()}(\${$parameter->getName()})";
                    }
                }
            }
        }
    }

    return $found;
}

/** @return list<class-string> clases de los ficheros bajo un directorio Http de app/ o de los módulos de fixtures */
function httpClasses(): array
{
    $files = array_filter(
        phpFilesUnder(base_path('app'), base_path('tests/Fixtures/Modules')),
        fn (string $file) => ! str_starts_with($file, base_path('app/Support').'/') && str_contains($file, '/Http/'),
    );
    $classes = [];
    foreach ($files as $file) {
        $source = (string) file_get_contents($file);
        if (preg_match('/^namespace\s+([^;]+);/m', $source, $ns) && preg_match('/^(?:(?:final|readonly|abstract)\s+)*class\s+(\w+)/m', $source, $cls)
            && class_exists($ns[1].'\\'.$cls[1])) {
            $classes[] = $ns[1].'\\'.$cls[1];
        }
    }

    return $classes;
}

it('REQ-CORE-092 · INV-001 · ninguna acción de controlador recibe un modelo Eloquent por vinculación implícita (T-17, issue #99)', function () {
    expect(httpClasses())->toContain(HealthController::class)   // no es un verde vacío
        ->and(implicitModelBindings(httpClasses()))->toBe([]);
});

it('REQ-CORE-092 · el detector de vinculación implícita detecta un parámetro tipado con un modelo (control)', function () {
    $bad = new class
    {
        public function show(AuditItem $item): void {}

        public function nullable(?AuditItem $item = null): void {}

        public function fine(string $publicId, Request $request): void {}
    };

    expect(implicitModelBindings([$bad::class]))->toHaveCount(2);
});

it('REQ-CORE-911 · moduleCodeFiles() incluye el dorado ZFIX y sus ficheros pasan T-17 y las reglas de modelo y de auditoría', function () {
    $files = array_map(fn (string $file) => str_replace(base_path().'/', '', $file), moduleCodeFiles());

    expect($files)->toContain(
        'tests/Fixtures/Modules/Zfix/Infrastructure/ZfixServiceProvider.php',
        'tests/Fixtures/Modules/Zfix/Domain/Models/FixtureThing.php',
        'tests/Fixtures/Modules/Zfix/Database/migrations/2026_12_12_000100_create_zfix_things_table.php',
    )->and(array_filter(t17Violations(moduleCodeFiles())))->toBe([])
        ->and(eloquentModelsIn(modelCandidateFiles()))->toContain(FixtureThing::class);
});
