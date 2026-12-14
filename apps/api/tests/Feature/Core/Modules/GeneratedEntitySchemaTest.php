<?php

use App\Support\Audit\Auditable;
use App\Support\Audit\AuditRegistry;
use App\Support\Audit\RecordsAudit;
use App\Support\Database\OrganizationSchema;
use App\Support\Organization\OrganizationModel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Modules\Zfix\Domain\Models\FixtureThing;
use Tests\Support\ProbeData;
use Tests\Support\RlsCatalog;

// Paso 0.10 · REQ-CORE-904 y 905 · La entidad que genera `make:module` (tabla del dorado `zfix_things`): esquema con RLS, privilegios
// exactos, modelo auditable y registro de auditoría. Pasa además, sin excepciones, los tests de catálogo del 0.7 y el 0.8
// (RlsCatalog) y el mapa de cobertura (058): aquí se comprueba con la tabla presente.

/**
 * Lo que debe cumplir una tabla generada, más allá del catálogo común (spec §10.1).
 *
 * @return list<string>
 */
function generatedTableViolations(string $table, string $connection = 'pgsql_owner'): array
{
    $db = DB::connection($connection);
    $violations = [];

    $organization = $db->selectOne("select is_nullable, column_default from information_schema.columns where table_schema = 'public' and table_name = ? and column_name = 'organization_id'", [$table]);
    if ($organization === null || $organization->is_nullable !== 'NO' || ! str_contains((string) $organization->column_default, 'app.current_organization_id()')) {
        $violations[] = 'organization_id debe ser NOT NULL con DEFAULT app.current_organization_id()';
    }

    $fk = $db->selectOne("select confdeltype from pg_constraint where conrelid = ?::regclass and contype = 'f' and confrelid = 'organizations'::regclass", [$table]);
    if ($fk === null || $fk->confdeltype !== 'r') {
        $violations[] = 'falta la FK RESTRICT a organizations';
    }

    $rls = $db->selectOne('select relrowsecurity, relforcerowsecurity from pg_class where oid = ?::regclass', [$table]);
    if (! $rls->relrowsecurity || ! $rls->relforcerowsecurity) {
        $violations[] = 'RLS ENABLE + FORCE';
    }
    $policies = $db->select('select polname, pg_get_expr(polqual, polrelid) as using_expr, pg_get_expr(polwithcheck, polrelid) as check_expr from pg_policy where polrelid = ?::regclass', [$table]);
    if (count($policies) !== 1 || $policies[0]->polname !== RlsCatalog::POLICY
        || $policies[0]->using_expr !== RlsCatalog::EXPECTED_PREDICATE || $policies[0]->check_expr !== RlsCatalog::EXPECTED_PREDICATE) {
        $violations[] = 'la política única de organización con USING y WITH CHECK';
    }

    $trigger = $db->selectOne("select count(*) as n from pg_trigger where tgrelid = ?::regclass and not tgisinternal and tgfoid = 'app.reject_archived_organization_writes'::regproc", [$table]);
    if ((int) $trigger->n !== 1) {
        $violations[] = 'falta el disparador de organización archivada';
    }

    foreach (['created_at', 'updated_at'] as $column) {
        $type = $db->selectOne("select data_type from information_schema.columns where table_schema = 'public' and table_name = ? and column_name = ?", [$table, $column]);
        if ($type === null || $type->data_type !== 'timestamp with time zone') {
            $violations[] = "{$column} debe ser TIMESTAMPTZ";
        }

        $default = $db->selectOne("select is_nullable, column_default from information_schema.columns where table_schema = 'public' and table_name = ? and column_name = ?", [$table, $column]);
        if ($default === null || $default->is_nullable !== 'NO' || preg_match('/now\(\)|current_timestamp/', strtolower((string) $default->column_default)) !== 1) {
            $violations[] = "{$column} debe ser NOT NULL DEFAULT now()";   // `useCurrent()` lo guarda PostgreSQL como CURRENT_TIMESTAMP (equivalente a now())
        }
    }

    $privileges = [];
    foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'] as $privilege) {
        if ($db->selectOne('select has_table_privilege(?, ?, ?) as ok', ['horarios_app', $table, $privilege])->ok) {
            $privileges[] = $privilege;
        }
    }
    $columnUpdates = $db->select('select attname from pg_attribute where attrelid = ?::regclass and attnum > 0 and not attisdropped and has_column_privilege(?, attrelid, attnum, ?)', [$table, 'horarios_app', 'UPDATE']);
    if ($privileges !== ['SELECT', 'INSERT'] || $columnUpdates !== []) {
        $violations[] = 'horarios_app debe tener exactamente SELECT e INSERT (sin UPDATE ni DELETE, ni siquiera por columna)';
    }
    if (! $db->selectOne('select has_sequence_privilege(?, ?, ?) as ok', ['horarios_app', $table.'_id_seq', 'USAGE'])->ok) {
        $violations[] = 'USAGE de la secuencia';
    }

    return $violations;
}

it('REQ-CORE-904 · la tabla generada cumple §10.1: organization_id con RLS forzada, FK RESTRICT, disparador, TIMESTAMPTZ y exactamente SELECT e INSERT', function () {
    expect(generatedTableViolations('zfix_things'))->toBe([]);
});

it('REQ-CORE-904 · la tabla generada pasa los tests de catálogo del 0.7 y el 0.8 sin excepciones', function () {
    $violations = RlsCatalog::violations('pgsql_owner', ['zfix_things']);

    expect(array_filter($violations))->toBe([])
        ->and(array_filter(RlsCatalog::violations('pgsql_owner')))->toBe([]);
});

it('REQ-CORE-904 · control positivo: cada defecto del stub pone el comprobador en rojo', function (string $case, string $expected) {
    ProbeData::ownerSandbox(function () use ($case, $expected) {
        $root = $case === 'sin raíz organizations' ? 'probe_organizations' : 'organizations';
        OrganizationSchema::create('gen_defect', $root, function (Blueprint $table) use ($case): void {
            match ($case) {
                'timestamps() sin zona' => $table->timestamps(),
                'timestampsTz() sin useCurrent' => $table->timestampsTz(),
                default => [$table->timestampTz('created_at')->useCurrent(), $table->timestampTz('updated_at')->useCurrent()],
            };
        }, $case === 'con UPDATE' ? ['SELECT', 'INSERT', 'UPDATE'] : ['SELECT', 'INSERT']);

        match ($case) {
            'sin FORCE' => DB::statement('alter table gen_defect no force row level security'),
            'sin política' => DB::statement('drop policy organization_isolation on gen_defect'),
            default => null,
        };

        expect(implode(' | ', generatedTableViolations('gen_defect')))->toContain($expected);
    });
})->with([
    ['sin FORCE', 'RLS ENABLE + FORCE'],
    ['sin política', 'la política única'],
    ['con UPDATE', 'exactamente SELECT e INSERT'],
    ['timestamps() sin zona', 'debe ser TIMESTAMPTZ'],
    ['timestampsTz() sin useCurrent', 'created_at debe ser NOT NULL DEFAULT now()'],
    ['sin raíz organizations', 'falta la FK RESTRICT a organizations'],
]);

it('REQ-CORE-904 · el modelo generado está en Domain/Models, es final, extiende OrganizationModel, implementa Auditable con RecordsAudit, genera el public_id en minúsculas y oculta id y organization_id', function () {
    $reflection = new ReflectionClass(FixtureThing::class);
    $model = new FixtureThing;

    expect($reflection->isFinal())->toBeTrue()
        ->and($reflection->getFileName())->toEndWith('/Zfix/Domain/Models/FixtureThing.php')
        ->and($model)->toBeInstanceOf(OrganizationModel::class)
        ->and($model)->toBeInstanceOf(Auditable::class)
        ->and(class_uses_recursive($model))->toContain(RecordsAudit::class)
        ->and($model->getHidden())->toContain('id', 'organization_id')
        ->and($model->auditValuePolicy())->toBe([])
        ->and($model->sensitiveAttributes())->toBe([])
        ->and($model->newUniqueId())->toMatch('/^[0-7][0-9a-hjkmnp-tv-z]{25}$/');   // ULID en minúsculas
});

it('REQ-CORE-905 · INV-003 · zfix_things tiene alias zfix_thing con su modelo y la vía «modelo» en el mapa de cobertura', function () {
    $registry = app(AuditRegistry::class);

    expect($registry->aliasForTable('zfix_things'))->toBe('zfix_thing')
        ->and($registry->morphMap()['zfix_thing'])->toBe(FixtureThing::class)
        ->and($registry->coverage()['zfix_things'])->toBe(['modelo' => FixtureThing::class]);
});
