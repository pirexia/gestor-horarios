<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Models\ProbeParent;
use Tests\Support\ProbeData;

// Paso 0.7 · Lo que el constructor de organización NO cubre lo frena la RLS, que aquí está ACTIVA (REQ-CORE-003; ADR-002 §3,
// sec#1). Cada caso es una operación masiva o sin modelo que se salta `OrganizationBuilder`. Si alguno dejara pasar una
// fila de otra organización, sería una fuga: el test lo vería. Por eso `app/` fuera de `app/Support` no puede usarlas (T-17).

const GAP_A = ProbeData::ORG_A;
const GAP_B = ProbeData::ORG_B;

beforeEach(fn () => ProbeData::seed());

/** SQLSTATE de «permiso denegado» o política de RLS incumplida. */
const GAP_RLS = '42501';

/** SQLSTATE de violación de clave foránea. */
const GAP_FK = '23503';

/**
 * Ejecuta un intento en un punto de guardado y devuelve el SQLSTATE con el que la base de datos lo rechazó (o null si no
 * lo rechazó). La transacción de la prueba sigue viva. Discriminar el código evita un verde por el motivo equivocado
 * (una columna mal escrita, una restricción única…): aquí solo vale lo que la RLS, el privilegio o la FK deben producir.
 */
function gapRejected(Closure $attempt): ?string
{
    try {
        DB::transaction($attempt);
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return null;
}

/** Estado completo de la tabla padre de una organización, leído con su propio contexto (la RLS decide qué ve). */
function gapState(int $organizationId): array
{
    return inOrganization($organizationId, fn () => ProbeParent::query()->orderBy('id')->get()->map(fn (ProbeParent $p) => $p->getAttributes())->all());
}

it('REQ-CORE-003 · insert masivo con organization_id de otra organización lo rechaza la RLS (WITH CHECK)', function () {
    $before = gapState(GAP_B);

    $attempts = [
        fn () => ProbeParent::query()->insert(['organization_id' => GAP_B, 'public_id' => ProbeData::parentPublicId(GAP_B, 7), 'code' => 'X-1', 'secret_note' => 'x']),
        fn () => DB::table('probe_parents')->insert(['organization_id' => GAP_B, 'public_id' => ProbeData::parentPublicId(GAP_B, 8), 'code' => 'X-2', 'secret_note' => 'x']),
        fn () => DB::table('probe_parents')->insertOrIgnore(['organization_id' => GAP_B, 'public_id' => ProbeData::parentPublicId(GAP_B, 9), 'code' => 'X-3', 'secret_note' => 'x']),
    ];
    foreach ($attempts as $attempt) {
        expect(inOrganization(GAP_A, fn () => gapRejected($attempt)))->toBe(GAP_RLS);
    }

    expect(gapState(GAP_B))->toBe($before)->and(gapState(GAP_A))->toHaveCount(3);
});

it('REQ-CORE-003 · upsert y updateOrInsert contra filas de otra organización no las crean ni las modifican', function () {
    $before = gapState(GAP_B);

    inOrganization(GAP_A, function () {
        // Misma clave natural que una fila de B: la RLS la oculta a A, así que intenta insertar con la organización de B.
        expect(gapRejected(fn () => ProbeParent::query()->upsert(
            [['organization_id' => GAP_B, 'public_id' => ProbeData::parentPublicId(GAP_B, 0), 'code' => 'P-1', 'secret_note' => 'SECUESTRADO']],
            ['organization_id', 'code'],
            ['secret_note'],
        )))->toBe(GAP_RLS);

        expect(gapRejected(fn () => DB::table('probe_parents')->updateOrInsert(
            ['organization_id' => GAP_B, 'code' => 'P-1'],
            ['public_id' => ProbeData::parentPublicId(GAP_B, 6), 'secret_note' => 'SECUESTRADO'],
        )))->toBe(GAP_RLS);
    });

    expect(gapState(GAP_B))->toBe($before);
});

it('REQ-CORE-003 · update masivo que cambia organization_id a otra organización lo rechaza la RLS y no mueve la fila', function () {
    inOrganization(GAP_A, function () {
        expect(gapRejected(fn () => ProbeParent::query()->update(['organization_id' => GAP_B])))->toBe(GAP_RLS)
            ->and(gapRejected(fn () => DB::table('probe_parents')->update(['organization_id' => GAP_B])))->toBe(GAP_RLS);
    });

    expect(gapState(GAP_A))->toHaveCount(3)->and(gapState(GAP_B))->toHaveCount(3);
});

it('REQ-CORE-003 · el pivote sin modelo (attach, detach, sync) no cruza organizaciones: FK compuesta y RLS', function () {
    $foreignId = inOrganization(GAP_B, fn () => ProbeParent::query()->where('code', 'P-1')->firstOrFail()->id);
    inOrganization(GAP_B, function () {
        $b1 = ProbeParent::query()->where('code', 'P-1')->firstOrFail();
        $b1->linked()->attach(ProbeParent::query()->where('code', 'P-2')->firstOrFail()->id);
    });

    inOrganization(GAP_A, function () use ($foreignId) {
        $own = ProbeParent::query()->where('code', 'P-1')->firstOrFail();
        $own2 = ProbeParent::query()->where('code', 'P-2')->firstOrFail();

        // Enlazar una fila propia con una de B: la FK compuesta (organization_id, id) lo impide.
        expect(gapRejected(fn () => $own->linked()->attach($foreignId)))->toBe(GAP_FK);

        // Los enlaces propios sí funcionan (el pivote toma la organización del contexto) y A solo ve los suyos.
        $own->linked()->attach($own2->id);
        expect($own->linked()->count())->toBe(1)
            ->and(DB::table('probe_parent_links')->count())->toBe(1)
            ->and(DB::table('probe_parent_links')->where('parent_id', $foreignId)->delete())->toBe(0);   // detach de un enlace de B

        $own->linked()->sync([]);   // sync borra solo lo propio
        expect(DB::table('probe_parent_links')->count())->toBe(0);
    });

    // El enlace de B sigue ahí.
    inOrganization(GAP_B, fn () => expect(DB::table('probe_parent_links')->count())->toBe(1));
});

it('REQ-CORE-003 · truncate no es posible para horarios_app (permiso denegado, 42501): ni la tabla de enlaces, que nada referencia', function () {
    // Determinista: horarios_app no tiene el privilegio, sin depender de que otra barrera (propiedad de la secuencia) falle a la vez.
    $privileges = DB::selectOne("select has_table_privilege('horarios_app', 'probe_parents', 'TRUNCATE') as parents, has_table_privilege('horarios_app', 'probe_parent_links', 'TRUNCATE') as links");
    expect($privileges->parents)->toBeFalse()->and($privileges->links)->toBeFalse();

    // `probe_parent_links` solo REFERENCIA a otras tablas: un truncate que fallara por una FK entrante daría otro código.
    inOrganization(GAP_A, function () {
        expect(gapRejected(fn () => DB::table('probe_parent_links')->truncate()))->toBe(GAP_RLS)
            ->and(gapRejected(fn () => DB::table('probe_parents')->truncate()))->toBe(GAP_RLS);
    });

    expect(gapState(GAP_A))->toHaveCount(3)->and(gapState(GAP_B))->toHaveCount(3);
});
