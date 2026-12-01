<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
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
