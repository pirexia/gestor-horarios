<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;
use Tests\Support\RlsCatalog;

// Paso 0.8 · Transiciones de estado y catálogo del disparador de archivada (INV-001, INV-015). REQ-CORE-074;
// DEC-77 y DEC-85; ADR-003 §10. Todo como horarios_owner dentro de transacciones que se revierten.

const ORG_STATES = ['activa', 'suspendida', 'archivada', 'en_purga'];

/** @return array<string, array{string, string, bool}> las 12 transiciones posibles, con si se admite (spec §5.5). */
function statusTransitions(): array
{
    $allowed = [
        'activa' => ['suspendida', 'archivada'],
        'suspendida' => ['activa', 'archivada'],
        'archivada' => ['activa', 'en_purga'],
        'en_purga' => [],
    ];
    $cases = [];
    foreach (ORG_STATES as $from) {
        foreach (ORG_STATES as $to) {
            if ($from !== $to) {
                $cases["{$from} a {$to}"] = [$from, $to, in_array($to, $allowed[$from], true)];
            }
        }
    }

    return $cases;
}

it('REQ-CORE-074 · solo se admiten las transiciones de la especificación', function (string $from, string $to, bool $allowed) {
    ProbeData::ownerSandbox(function () use ($from, $to, $allowed) {
        OrganizationData::create(303, $from);

        $state = 'ok';
        try {
            DB::transaction(fn () => OrganizationData::setStatus(303, $to));
        } catch (QueryException $e) {
            $state = $e->errorInfo[0];
        }

        expect($state)->toBe($allowed ? 'ok' : '23514')
            ->and(DB::selectOne('select status from organizations where id = 303')->status)->toBe($allowed ? $to : $from);
    });
})->with(statusTransitions());

it('REQ-CORE-074 · actualizar sin cambiar el estado no es una transición (también en en_purga)', function () {
    ProbeData::ownerSandbox(function () {
        OrganizationData::create(303, 'en_purga');

        expect(DB::update("update organizations set status = 'en_purga', name = 'Organización Ficticia C' where id = 303"))->toBe(1);
    });
});

it('REQ-CORE-074 · las funciones de disparador son de horarios_owner, sin SECURITY DEFINER y con search_path fijo (ADR-003 §10)', function () {
    $functions = DB::select(<<<'SQL'
        select p.proname, pg_get_userbyid(p.proowner) as owner, p.prosecdef, p.proconfig::text as config
        from pg_proc p join pg_namespace n on n.oid = p.pronamespace
        where n.nspname = 'app' and p.prorettype = 'trigger'::regtype order by p.proname
        SQL);

    expect(array_column($functions, 'proname'))->toBe([
        'enforce_branch_timezone', 'enforce_organization_status_transition', 'reject_archived_organization_writes',
        'reject_system_role_permission_writes', 'reject_system_role_writes', 'set_audit_created_at',
    ]);
    foreach ($functions as $function) {
        expect($function->owner)->toBe('horarios_owner')->and($function->prosecdef)->toBeFalse()
            ->and($function->config)->toContain('search_path=pg_catalog, pg_temp');
    }
});

it('REQ-CORE-074 · toda tabla de organización del esquema migrado que referencia organizations tiene el disparador', function () {
    expect(RlsCatalog::violations()['archived_trigger'])->toBe([]);
});

it('REQ-CORE-074 · el catálogo falla si a una tabla le falta el disparador, está deshabilitado o no cubre las tres operaciones', function (string $sabotage) {
    ProbeData::ownerSandbox(function () use ($sabotage) {
        OrganizationSchema::create('trg_table', 'organizations', fn (Blueprint $table) => $table->text('label')->nullable());
        expect(RlsCatalog::violations('pgsql_owner', ['trg_table'])['archived_trigger'])->toBe([]);

        DB::unprepared($sabotage);

        expect(RlsCatalog::violations('pgsql_owner', ['trg_table'])['archived_trigger'])->toHaveCount(1);
    });
})->with([
    'sin disparador' => ['drop trigger reject_archived_organization_writes on trg_table'],
    'deshabilitado' => ['alter table trg_table disable trigger reject_archived_organization_writes'],
    'sin DELETE' => ['drop trigger reject_archived_organization_writes on trg_table; create trigger reject_archived_organization_writes before insert or update on trg_table for each row execute function app.reject_archived_organization_writes()'],
    'con condición' => ['drop trigger reject_archived_organization_writes on trg_table; create trigger reject_archived_organization_writes before insert or update or delete on trg_table for each row when (false) execute function app.reject_archived_organization_writes()'],
    'AFTER' => ['drop trigger reject_archived_organization_writes on trg_table; create trigger reject_archived_organization_writes after insert or update or delete on trg_table for each row execute function app.reject_archived_organization_writes()'],
]);

it('REQ-CORE-074 · el catálogo falla con una tabla escrita a mano que referencia organizations sin protegerla, y pasa con protectArchived()', function () {
    ProbeData::ownerSandbox(function () {
        DB::statement('create table trg_hand (id bigint primary key, organization_id bigint not null references organizations (id) on delete restrict)');
        expect(RlsCatalog::violations('pgsql_owner', ['trg_hand'])['archived_trigger'])->toHaveCount(1);

        OrganizationSchema::protectArchived('trg_hand');
        expect(RlsCatalog::violations('pgsql_owner', ['trg_hand'])['archived_trigger'])->toBe([]);
    });
});

it('REQ-CORE-074 · las tablas de sonda no llevan el disparador (no referencian la raíz real)', function () {
    expect(DB::selectOne("select count(*) as n from pg_trigger where tgrelid = 'probe_parents'::regclass and not tgisinternal")->n)->toBe(0);
});
