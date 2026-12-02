<?php

use App\Support\Organization\OrganizationContext;
use App\Support\Organization\OrganizationContextMissing;
use App\Support\Organization\OrganizationIdImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\Models\ProbeChild;
use Tests\Fixtures\Models\ProbeParent;
use Tests\Support\ProbeData;

// Paso 0.7 · Scope de Eloquent AISLADO de la RLS (INV-001, INV-015). Spec §11.2.
//
// Sin la transacción exterior de RefreshDatabase y con RLS DESACTIVADA en las tablas de sonda: lo único que separa A de
// B es el scope global. Un test que pasa con la RLS puesta no prueba el scope.

const SC_A = ProbeData::ORG_A;
const SC_B = ProbeData::ORG_B;

beforeEach(function () {
    ProbeData::seedWithModels();
    $this->disableProbeRls();
});

it('REQ-CORE-002 · con RLS desactivada, listar, contar, existencia, agregados y relaciones (anticipada y perezosa) solo ven A', function () {
    inOrganization(SC_A, function () {
        expect(ProbeParent::query()->count())->toBe(3)
            ->and(ProbeParent::query()->exists())->toBeTrue()
            ->and(ProbeParent::query()->pluck('secret_note')->unique()->values()->all())->toBe([ProbeData::SENTINEL_A])
            ->and((int) ProbeParent::query()->max('organization_id'))->toBe(SC_A)
            ->and((int) ProbeParent::query()->min('organization_id'))->toBe(SC_A)
            ->and(ProbeParent::query()->where('code', 'P-1')->count())->toBe(1)
            ->and(ProbeChild::query()->count())->toBe(3);

        $eager = ProbeParent::query()->with('children')->get();
        expect($eager)->toHaveCount(3)
            ->and($eager->flatMap->children->pluck('organization_id')->unique()->values()->all())->toBe([SC_A]);

        $lazy = ProbeParent::query()->firstOrFail();
        expect($lazy->children()->count())->toBe(1)
            ->and($lazy->children->every(fn ($c) => $c->organization_id === SC_A))->toBeTrue()
            ->and($lazy->children->first()->parent->organization_id)->toBe(SC_A);
    });

    // Y B ve lo suyo.
    inOrganization(SC_B, fn () => expect(ProbeParent::query()->pluck('secret_note')->unique()->values()->all())->toBe([ProbeData::SENTINEL_B]));

    // La RLS está de verdad desactivada: sin scope, el constructor crudo ve las dos organizaciones.
    expect(DB::table('probe_parents')->count())->toBe(6);
});

it('REQ-CORE-022 · buscar por clave interna o por public_id una fila de B desde A da «no encontrado», igual que una inexistente', function () {
    $b = ProbeData::platformRows('probe_parents', 'organization_id = '.SC_B)[0];

    inOrganization(SC_A, function () use ($b) {
        expect(ProbeParent::query()->find($b->id))->toBeNull()
            ->and(ProbeParent::query()->find(999999))->toBeNull()
            ->and(ProbeParent::query()->where('public_id', $b->public_id)->first())->toBeNull()
            ->and(ProbeParent::query()->where('public_id', ProbeData::parentPublicId(1, 1))->first())->toBeNull();

        $foreign = $inexistent = null;
        try {
            ProbeParent::query()->findOrFail($b->id);
        } catch (ModelNotFoundException $e) {
            $foreign = [$e::class, $e->getModel()];
        }
        try {
            ProbeParent::query()->findOrFail(999999);
        } catch (ModelNotFoundException $e) {
            $inexistent = [$e::class, $e->getModel()];
        }
        expect($foreign)->toBe($inexistent)->and($foreign)->not->toBeNull();
    });
});

it('REQ-CORE-024 · actualizar o borrar por clave una fila de B desde A afecta a cero filas y B queda intacta', function () {
    $b = ProbeData::platformRows('probe_parents', 'organization_id = '.SC_B)[0];

    inOrganization(SC_A, function () use ($b) {
        expect(ProbeParent::query()->whereKey($b->id)->update(['code' => 'HACKED']))->toBe(0)
            ->and(ProbeParent::query()->whereKey($b->id)->delete())->toBe(0)
            ->and(ProbeParent::destroy($b->id))->toBe(0);
    });

    $after = ProbeData::platformRows('probe_parents', 'id = '.$b->id);
    expect($after)->toHaveCount(1)->and($after[0]->code)->toBe($b->code)->and((int) $after[0]->organization_id)->toBe(SC_B);
});

it('REQ-CORE-023 · organization_id no es asignable en masa ni modificable: no se persiste ninguna fila con el de B', function () {
    // Asignación en masa: se ignora y la fila queda en A.
    $created = inOrganization(SC_A, fn () => ProbeParent::query()->create([
        'public_id' => (string) Str::ulid(), 'code' => 'MASA', 'secret_note' => 's', 'organization_id' => SC_B,
    ]));
    expect((int) $created->organization_id)->toBe(SC_A);

    // Asignación directa del atributo: se rechaza, no se persiste.
    expect(fn () => inOrganization(SC_A, function () {
        $model = new ProbeParent(['public_id' => (string) Str::ulid(), 'code' => 'DIRECTO', 'secret_note' => 's']);
        $model->organization_id = SC_B;
        $model->save();
    }))->toThrow(OrganizationIdImmutable::class);

    // Cambiar el organization_id de una fila de A: se rechaza y la fila conserva el suyo.
    expect(fn () => inOrganization(SC_A, function () {
        $row = ProbeParent::query()->where('code', 'P-1')->firstOrFail();
        $row->organization_id = SC_B;
        $row->save();
    }))->toThrow(OrganizationIdImmutable::class);

    expect(fn () => inOrganization(SC_A, function () {
        ProbeParent::query()->where('code', 'P-2')->firstOrFail()->update(['organization_id' => SC_B]);
    }))->not->toThrow(OrganizationIdImmutable::class); // no asignable: la clave se descarta y no hay cambio

    expect(ProbeData::platformRows('probe_parents', "code in ('MASA','DIRECTO')"))->toHaveCount(1);
    expect(array_map(fn ($r) => (int) $r->organization_id, ProbeData::platformRows('probe_parents', "code in ('MASA','P-1','P-2') and organization_id = ".SC_A)))->toHaveCount(3);
    expect(ProbeData::platformRows('probe_parents', 'organization_id = '.SC_B." and code in ('MASA','DIRECTO')"))->toBe([]);
});

it('REQ-CORE-009 · el contexto no se hereda: A, luego B, luego nada, también tras una excepción', function () {
    $context = app(OrganizationContext::class);
    $setting = fn () => DB::selectOne("select nullif(current_setting('app.organization_id', true), '') as v")->v;

    // Primera unidad: A, termina con excepción.
    try {
        inOrganization(SC_A, function () {
            expect(ProbeParent::query()->count())->toBe(3);
            throw new RuntimeException('falla la unidad de trabajo');
        });
    } catch (RuntimeException) {
    }
    expect($context->hasContext())->toBeFalse()->and(DB::transactionLevel())->toBe(0)->and($setting())->toBeNull();

    // Segunda: B, solo ve B.
    inOrganization(SC_B, function () {
        expect(ProbeParent::query()->pluck('secret_note')->unique()->values()->all())->toBe([ProbeData::SENTINEL_B]);
    });

    // Tercera: sin contexto. ORM con error tipado; SQL nativo, cero filas (reactivar RLS para este punto).
    expect($context->hasContext())->toBeFalse()->and($setting())->toBeNull();
    expect(fn () => ProbeParent::query()->count())->toThrow(OrganizationContextMissing::class);

    DB::connection('pgsql_owner')->statement('alter table probe_parents enable row level security');
    expect(DB::select('select * from probe_parents'))->toBe([]);
});

it('REQ-CORE-037 · con transacción real, tras salir de B vuelven A en la variable de PostgreSQL y en el prefijo de caché, también si lanza', function () {
    $context = app(OrganizationContext::class);
    $setting = fn () => DB::selectOne("select nullif(current_setting('app.organization_id', true), '') as v")->v;

    inOrganization(SC_A, function () use ($context, $setting) {
        $before = $context->cachePrefix();
        inOrganization(SC_B, fn () => expect($context->cachePrefix())->not->toBe($before));
        expect($setting())->toBe((string) SC_A)->and($context->cachePrefix())->toBe($before)->and($context->organizationId())->toBe(SC_A);

        try {
            inOrganization(SC_B, fn () => throw new RuntimeException('falla el bloque interior'));
        } catch (RuntimeException) {
        }
        expect($setting())->toBe((string) SC_A)->and($context->cachePrefix())->toBe($before)->and(DB::transactionLevel())->toBe(1);
    });

    expect($setting())->toBeNull()->and(DB::transactionLevel())->toBe(0);
});
