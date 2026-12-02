<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Models\ProbeParent;
use Tests\Support\ProbeData;

// Paso 0.7 · RLS sobre PostgreSQL real, conectado como horarios_app (INV-001, INV-015). Spec §11.3.

const A = ProbeData::ORG_A;
const B = ProbeData::ORG_B;

beforeEach(fn () => ProbeData::seed());

/** SQLSTATE de la excepción que lanza el cierre (en un punto de guardado: un error aborta la transacción). */
function sqlState(Closure $callback): ?string
{
    try {
        DB::transaction($callback);
    } catch (QueryException $e) {
        return $e->errorInfo[0] ?? null;
    }

    return null;
}

it('REQ-CORE-004 · en el contexto A, constructor, SQL nativo y recuentos solo ven filas de A', function () {
    ProbeData::context(A);

    expect(DB::table('probe_parents')->count())->toBe(3)
        ->and(ProbeData::organizationsSeen('probe_parents'))->toBe([A])
        ->and(ProbeData::organizationsSeen('probe_children'))->toBe([A])
        ->and(array_unique(array_column(DB::select('select secret_note from probe_parents'), 'secret_note')))->toBe([ProbeData::SENTINEL_A])
        ->and(DB::selectOne('select count(*) as n from probe_children')->n)->toBe(3);

    ProbeData::context(B);
    expect(ProbeData::organizationsSeen('probe_parents'))->toBe([B])
        ->and(DB::table('probe_parents')->pluck('secret_note')->unique()->all())->toBe([ProbeData::SENTINEL_B]);
});

it('REQ-CORE-005 · sin contexto, la lectura por SQL nativo devuelve cero filas', function () {
    ProbeData::context(null);
    expect(DB::select('select * from probe_parents'))->toBe([])
        ->and(DB::table('probe_children')->count())->toBe(0);

    // Una variable nunca fijada en la transacción tampoco concede nada: la prueba anterior la deja vacía,
    // así que se comprueba además con la variable explícitamente ausente en una transacción anidada.
    DB::select("select set_config('app.organization_id', '', true)");
    expect(DB::selectOne('select app.current_organization_id() as id')->id)->toBeNull();
});

it('REQ-CORE-025 · sin contexto, insertar se rechaza y actualizar o borrar afecta a cero filas', function () {
    ProbeData::context(null);

    // Con la organización explícita: solo WITH CHECK lo rechaza (no el NOT NULL). 42501 = insufficient_privilege.
    $explicit = fn () => DB::table('probe_parents')->insert([
        'organization_id' => A, 'public_id' => 'ZZ000000000000000000000000', 'code' => 'X-1', 'secret_note' => 'sin contexto',
    ]);
    expect(sqlState($explicit))->toBe('42501');

    // Sin la columna: el DEFAULT es NULL y también se rechaza.
    $implicit = fn () => DB::table('probe_parents')->insert([
        'public_id' => 'ZZ000000000000000000000001', 'code' => 'X-2', 'secret_note' => 'sin contexto',
    ]);
    expect(sqlState($implicit))->not->toBeNull();

    ProbeData::context(null);
    expect(DB::update("update probe_parents set code = 'HACKED'"))->toBe(0)
        ->and(DB::delete('delete from probe_parents'))->toBe(0);

    ProbeData::context(A);
    expect(DB::table('probe_parents')->count())->toBe(3)
        ->and(DB::table('probe_parents')->where('code', 'HACKED')->count())->toBe(0);
});

it('REQ-CORE-006 · WITH CHECK rechaza insertar en otra organización y mover una fila a ella', function () {
    ProbeData::context(A);

    $insertB = fn () => DB::table('probe_parents')->insert([
        'organization_id' => B, 'public_id' => 'ZZ000000000000000000000002', 'code' => 'X-3', 'secret_note' => 'cruce',
    ]);
    expect(sqlState($insertB))->toBe('42501');

    $moveToB = fn () => DB::update('update probe_parents set organization_id = ? where code = ?', [B, 'P-1']);
    expect(sqlState($moveToB))->toBe('42501');

    expect(DB::table('probe_parents')->where('organization_id', A)->count())->toBe(3);
});

it('REQ-CORE-026 · actualizar o borrar sin filtro solo cambia filas de A y deja intactas las de B', function () {
    ProbeData::context(A);
    expect(DB::update("update probe_parents set secret_note = 'MODIFICADO'"))->toBe(3)
        ->and(DB::delete('delete from probe_children'))->toBe(3);

    ProbeData::context(B);
    expect(DB::table('probe_parents')->pluck('secret_note')->unique()->all())->toBe([ProbeData::SENTINEL_B])
        ->and(DB::table('probe_children')->count())->toBe(3);
});

it('REQ-CORE-028 · insertar por SQL nativo sin la columna deja la organización del contexto', function () {
    ProbeData::context(A);
    DB::insert("insert into probe_parents (public_id, code, secret_note) values ('ZZ000000000000000000000003', 'P-9', 'por defecto')");

    expect(DB::selectOne("select organization_id from probe_parents where code = 'P-9'")->organization_id)->toBe(A);

    ProbeData::context(B);
    expect(DB::table('probe_parents')->where('code', 'P-9')->count())->toBe(0);
});

it('REQ-CORE-027 · la FK compuesta rechaza un hijo de A que apunta a un padre de B, también como horarios_platform', function () {
    // Como horarios_app: el padre de B se lee desde el contexto B y el hijo se escribe en A.
    ProbeData::context(B);
    $parentOfB = (int) DB::table('probe_parents')->where('code', 'P-1')->value('id');
    ProbeData::context(A);

    $crossReference = fn () => DB::table('probe_children')->insert(['parent_id' => $parentOfB, 'label' => 'cruce']);
    expect(sqlState($crossReference))->toBe('23503');
});

it('REQ-CORE-027 · la FK compuesta también se cumple con el rol de plataforma (BYPASSRLS)', function () {
    $platform = DB::connection('pgsql_platform');
    $platform->beginTransaction();

    try {
        $parentOfB = $platform->table('probe_parents')->insertGetId([
            'organization_id' => B, 'public_id' => 'ZZ000000000000000000000004', 'code' => 'PL-1', 'secret_note' => 'sintético',
        ]);
        $crossReference = fn () => $platform->table('probe_children')->insert([
            'organization_id' => A, 'parent_id' => $parentOfB, 'label' => 'cruce',
        ]);
        expect(sqlState($crossReference))->toBe('23503');
    } finally {
        $platform->rollBack();
    }
});

it('REQ-CORE-033 · DEC-25: insertar con un contexto de organización inexistente falla por la FK a la raíz y no deja fila', function () {
    ProbeData::seedOrganizations();
    ProbeData::context(999);   // organización que no existe en la raíz: pasa la política (id = contexto) pero no la FK

    $insert = fn () => DB::insert("insert into probe_parents (public_id, code, secret_note) values ('0Z000000000000000000000001', 'HUERFANA', 'x')");
    $explicit = fn () => DB::insert("insert into probe_parents (organization_id, public_id, code, secret_note) values (999, '0Z000000000000000000000002', 'HUERFANA-2', 'x')");

    foreach ([$insert, $explicit] as $attempt) {
        DB::statement('savepoint antes');
        expect($attempt)->toThrow(function (QueryException $e) {
            expect($e->getCode())->toBe('23503')->and($e->getMessage())->toContain('probe_parents_organization_id_foreign');
        });
        DB::statement('rollback to savepoint antes');
    }

    expect(DB::table('probe_parents')->where('code', 'like', 'HUERFANA%')->count())->toBe(0);
});

it('REQ-CORE-020 · el public_id de la sonda es text con CHECK ULID: rechaza minúsculas, longitud y caracteres fuera de Crockford, también en la raíz', function (string $invalid) {
    ProbeData::seedOrganizations();
    ProbeData::context(A);

    DB::statement('savepoint antes');
    expect(fn () => DB::table('probe_parents')->insert(['public_id' => $invalid, 'code' => 'ULID-X', 'secret_note' => 'x']))
        ->toThrow(function (QueryException $e) {
            expect($e->getCode())->toBe('23514')->and($e->getMessage())->toContain('probe_parents_public_id_ulid');
        });
    DB::statement('rollback to savepoint antes');

    expect(fn () => DB::connection('pgsql_platform')->table('probe_organizations')->insert(['id' => 404, 'public_id' => $invalid, 'name' => 'Organización Ficticia X']))
        ->toThrow(function (QueryException $e) {
            expect($e->getCode())->toBe('23514')->and($e->getMessage())->toContain('probe_organizations_public_id_ulid');
        });
})->with([
    'minúsculas' => '0z000000000000000000000001',
    'corto' => '0Z00000000000000000000001',
    'largo' => '0Z0000000000000000000000001',
    'carácter U (fuera de Crockford)' => '0U000000000000000000000001',
    'carácter L' => '0L000000000000000000000001',
]);

it('REQ-CORE-020 · public_id de la sonda es text (no char) y la raíz de sonda lleva updated_at', function () {
    $types = array_column(DB::select(
        "select table_name, column_name, data_type from information_schema.columns
         where table_name in ('probe_parents', 'probe_organizations') and column_name in ('public_id', 'updated_at')",
    ), 'data_type', 'column_name');

    expect(DB::selectOne("select data_type from information_schema.columns where table_name = 'probe_organizations' and column_name = 'public_id'")->data_type)->toBe('text')
        ->and(DB::selectOne("select data_type from information_schema.columns where table_name = 'probe_parents' and column_name = 'public_id'")->data_type)->toBe('text')
        ->and(DB::selectOne("select data_type from information_schema.columns where table_name = 'probe_organizations' and column_name = 'updated_at'")->data_type)->toBe('timestamp with time zone')
        ->and($types)->toHaveKey('updated_at');
});

it('REQ-CORE-024 · con RLS activa, insert, upsert y update masivos con el organization_id de B desde A fallan y no dejan filas', function () {
    ProbeData::seedOrganizations();
    ProbeData::context(A);
    $row = fn (string $code, int $org) => ['organization_id' => $org, 'public_id' => '0Y000000000000000000000'.str_pad($code, 3, '0', STR_PAD_LEFT), 'code' => 'M-'.$code, 'secret_note' => 'masivo'];

    $attempts = [
        'insert masivo (query builder)' => fn () => DB::table('probe_parents')->insert([$row('1', B), $row('2', A)]),
        'insert masivo (Eloquent, sin eventos)' => fn () => inOrganization(A, fn () => ProbeParent::query()->insert([$row('3', B)])),
        'upsert' => fn () => DB::table('probe_parents')->upsert([$row('4', B)], ['organization_id', 'code'], ['secret_note']),
        'insertOrIgnore' => fn () => DB::table('probe_parents')->insertOrIgnore([$row('5', B)]),
        'update masivo (query builder)' => fn () => DB::table('probe_parents')->update(['organization_id' => B]),
        'update masivo (Eloquent)' => fn () => inOrganization(A, fn () => ProbeParent::query()->update(['organization_id' => B])),
    ];

    foreach ($attempts as $name => $attempt) {
        DB::statement('savepoint antes');
        expect($attempt)->toThrow(QueryException::class, '', "{$name} debía fallar");
        DB::statement('rollback to savepoint antes');
    }

    expect(DB::table('probe_parents')->count())->toBe(3)                       // solo las 3 de A: ninguna fila nueva
        ->and(DB::table('probe_parents')->where('organization_id', '<>', A)->count())->toBe(0)
        ->and(DB::table('probe_parents')->where('code', 'like', 'M-%')->count())->toBe(0);
});
