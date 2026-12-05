<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProbeData;

// Paso 0.8 · Entrega 1 · El cuarto rol sobre la raíz de sonda (D-50, DEC-52 y DEC-75; REQ-CORE-061 y 073).
// La raíz real `organizations` y su `SELECT (id, public_id)` llegan en la entrega 2: aquí la sonda `probe_organizations`
// (tiene `public_id`, `name` y RLS forzada como la raíz) demuestra que el mecanismo es el previsto: BYPASSRLS más un
// privilegio por COLUMNAS, sin contexto, y que cualquier otra columna se rechaza. La concesión es temporal y se retira siempre.

/** Ejecuta el bloque con `SELECT (id, public_id)` concedido al resolutor sobre la raíz de sonda. */
function withResolverGrant(Closure $callback): void
{
    $owner = DB::connection('pgsql_owner');
    $owner->statement('grant select (id, public_id) on probe_organizations to horarios_resolver');
    try {
        $callback();
    } finally {
        $owner->statement('revoke all on probe_organizations from horarios_resolver');
        DB::purge('pgsql_resolver');
    }
}

function resolverState(string $sql): string
{
    try {
        DB::connection('pgsql_resolver')->select($sql);

        return 'ok';
    } catch (QueryException $e) {
        return (string) $e->errorInfo[0];
    }
}

it('REQ-CORE-073 · con SELECT (id, public_id) el resolutor traduce el public_id sin contexto (BYPASSRLS), y la columna name se rechaza', function () {
    ProbeData::seedOrganizations();

    withResolverGrant(function () {
        $publicId = ProbeData::organizationPublicId(ProbeData::ORG_A);
        $row = DB::connection('pgsql_resolver')->selectOne('select id from probe_organizations where public_id = ?', [$publicId]);
        expect($row->id)->toBe(ProbeData::ORG_A);

        // Sin contexto y con la RLS forzada de la raíz, ve TODAS las filas (BYPASSRLS) solo en las columnas concedidas.
        expect(DB::connection('pgsql_resolver')->selectOne('select count(*) as n from probe_organizations')->n)->toBe(2)
            ->and(DB::connection('pgsql_resolver')->selectOne('select id from probe_organizations where public_id = ?', ['01K00000000000000000000999']))->toBeNull();

        expect(resolverState('select name from probe_organizations'))->toBe('42501')
            ->and(resolverState('select * from probe_organizations'))->toBe('42501')
            ->and(resolverState('select id, public_id, created_at from probe_organizations'))->toBe('42501')
            ->and(resolverState("insert into probe_organizations (public_id, name) values ('x', 'x')"))->toBe('42501')
            ->and(resolverState("update probe_organizations set public_id = 'x'"))->toBe('42501')
            ->and(resolverState('delete from probe_organizations'))->toBe('42501')
            ->and(resolverState('select count(*) from probe_parents'))->toBe('42501');
    });

    // Retirada la concesión, vuelve a no leer nada (la lista cerrada de REQ-CORE-061 lo vigila en el resto de la suite).
    expect(resolverState('select id from probe_organizations'))->toBe('42501');
});

it('REQ-CORE-073 · sin BYPASSRLS el mismo privilegio de columnas no bastaría: la aplicación, con RLS, no ve la raíz sin contexto', function () {
    ProbeData::seedOrganizations();

    // Contraste del mecanismo: horarios_app lee la sonda con la política forzada; sin contexto, cero filas.
    expect(DB::selectOne('select count(*) as n from probe_organizations')->n)->toBe(0);
});
