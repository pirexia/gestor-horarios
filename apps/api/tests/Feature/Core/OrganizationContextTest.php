<?php

use App\Support\Organization\OrganizationContext;
use App\Support\Organization\OrganizationContextMissing;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Models\ProbeChild;
use Tests\Fixtures\Models\ProbeParent;
use Tests\Support\ProbeData;

// Paso 0.7 · Contexto de organización y ORM (INV-001, INV-015). Spec §11.2.

const CTX_A = ProbeData::ORG_A;
const CTX_B = ProbeData::ORG_B;

beforeEach(fn () => ProbeData::seed());

it('REQ-CORE-001 · sin contexto, listar, buscar, contar, crear, actualizar y borrar lanzan el error tipado y no tocan filas', function () {
    $row = inOrganization(CTX_A, fn () => ProbeParent::query()->firstOrFail());
    $originalCode = $row->code;

    $operations = [
        'listar' => fn () => ProbeParent::query()->get(),
        'buscar' => fn () => ProbeParent::query()->find($row->getKey()),
        'contar' => fn () => ProbeParent::query()->count(),
        'existencia' => fn () => ProbeParent::query()->exists(),
        'crear' => fn () => ProbeParent::query()->create(['public_id' => (string) Str::ulid(), 'code' => 'X-1', 'secret_note' => 's']),
        'actualizar (instancia)' => fn () => $row->update(['code' => 'HACKED']),
        'actualizar (consulta)' => fn () => ProbeParent::query()->whereKey($row->getKey())->update(['code' => 'HACKED']),
        'borrar (instancia)' => fn () => $row->delete(),
        'borrar (consulta)' => fn () => ProbeParent::query()->whereKey($row->getKey())->delete(),
    ];

    foreach ($operations as $name => $operation) {
        expect($operation)->toThrow(OrganizationContextMissing::class, '', "operación: {$name}");
    }

    // Y nada cambió (ni escrito ni borrado).
    inOrganization(CTX_A, function () use ($row, $originalCode) {
        expect(ProbeParent::query()->count())->toBe(3)
            ->and(ProbeParent::query()->whereKey($row->getKey())->value('code'))->toBe($originalCode);
    });
});

it('REQ-CORE-001 · organizationId() lanza fuera de un contexto y devuelve el ID dentro', function () {
    $context = app(OrganizationContext::class);

    expect(fn () => $context->organizationId())->toThrow(OrganizationContextMissing::class)
        ->and($context->hasContext())->toBeFalse()
        ->and(inOrganization(CTX_A, fn () => $context->organizationId()))->toBe(CTX_A)
        ->and($context->hasContext())->toBeFalse();
});

it('REQ-CORE-003 · crear en el contexto A sin indicar organization_id guarda el de A', function () {
    $created = inOrganization(CTX_A, fn () => ProbeParent::query()->create([
        'public_id' => (string) Str::ulid(), 'code' => 'NUEVO', 'secret_note' => 'sintetico',
    ]));

    expect((int) $created->organization_id)->toBe(CTX_A);

    inOrganization(CTX_A, fn () => expect((int) DB::table('probe_parents')->where('code', 'NUEVO')->value('organization_id'))->toBe(CTX_A));
    inOrganization(CTX_B, fn () => expect(DB::table('probe_parents')->where('code', 'NUEVO')->count())->toBe(0));

    // Una hija creada por la relación hereda la organización del contexto y apunta a su padre.
    $child = inOrganization(CTX_A, fn () => ProbeParent::query()->where('code', 'NUEVO')->firstOrFail()->children()->create(['label' => 'hija']));
    expect((int) $child->organization_id)->toBe(CTX_A);
});

it('REQ-CORE-037 · el anidamiento restaura A tras salir de B, también si el bloque interior lanza (con RefreshDatabase)', function () {
    $context = app(OrganizationContext::class);
    $setting = fn () => DB::selectOne("select nullif(current_setting('app.organization_id', true), '') as v")->v;

    inOrganization(CTX_A, function () use ($context, $setting) {
        expect($setting())->toBe((string) CTX_A);

        inOrganization(CTX_B, function () use ($context, $setting) {
            expect($setting())->toBe((string) CTX_B)->and($context->organizationId())->toBe(CTX_B);
        });
        expect($setting())->toBe((string) CTX_A)->and($context->organizationId())->toBe(CTX_A);

        try {
            inOrganization(CTX_B, fn () => throw new RuntimeException('falla el bloque interior'));
        } catch (RuntimeException) {
        }
        expect($setting())->toBe((string) CTX_A)->and($context->organizationId())->toBe(CTX_A);
    });
});

it('REQ-CORE-037 · una consulta fallida en el bloque interior no impide restaurar A', function () {
    $setting = fn () => DB::selectOne("select nullif(current_setting('app.organization_id', true), '') as v")->v;

    inOrganization(CTX_A, function () use ($setting) {
        try {
            inOrganization(CTX_B, fn () => DB::select('select * from tabla_que_no_existe'));
        } catch (QueryException) {
        }
        expect($setting())->toBe((string) CTX_A)->and(app(OrganizationContext::class)->organizationId())->toBe(CTX_A);
    });
});

it('REQ-CORE-053 · inOrganization actúa como A y al terminar el contexto queda limpio', function () {
    $context = app(OrganizationContext::class);

    $seen = inOrganization(CTX_A, fn () => ProbeParent::query()->pluck('secret_note')->unique()->values()->all());

    expect($seen)->toBe([ProbeData::SENTINEL_A])
        ->and($context->hasContext())->toBeFalse()
        ->and(DB::selectOne("select nullif(current_setting('app.organization_id', true), '') as v")->v)->toBeNull();

    // La comprobación de la clase base no se queja de un test limpio.
    $this->assertOrganizationContextClean();
});

it('REQ-CORE-053 · la clase base de tests falla si un test deja contexto residual (el sabotaje: quitar la comprobación del tearDown)', function (string $leak, bool $fails) {
    $fixture = base_path('tests/Fixtures/Leak/LeakProbeTest.php');
    $process = new Process(
        [PHP_BINARY, base_path('vendor/bin/phpunit'), $fixture, '--filter', $leak],
        base_path(),
    );
    $process->run();
    $output = $process->getOutput().$process->getErrorOutput();

    if ($fails) {
        expect($process->getExitCode())->not->toBe(0)->and($output)->toContain('REQ-CORE-053');
    } else {
        expect($process->getExitCode())->toBe(0, $output);
    }
})->with([
    'servicio con organización' => ['test_leaks_in_memory', true],
    'transacción con app.organization_id' => ['test_leaks_in_transaction', true],
    'test limpio' => ['test_is_clean', false],
]);

it('REQ-CORE-001 · el modelo hijo sin contexto también falla', function () {
    expect(fn () => ProbeChild::query()->count())->toThrow(OrganizationContextMissing::class);
});
