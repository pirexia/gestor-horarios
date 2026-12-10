<?php

use App\Support\Audit\Auditable;
use App\Support\Audit\AuditChanges;
use App\Support\Audit\AuditRegistry;
use App\Support\Audit\AuditValue;
use App\Support\Audit\InvalidAuditData;
use App\Support\Audit\RecordsAudit;
use App\Support\Organization\OrganizationModel;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Models\ProbeParent;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;
use Tests\Fixtures\Modules\Auditoria\Models\AuditLine;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;

// Paso 0.9 · Contrato `Auditable` y catálogo (INV-003, INV-015). REQ-CORE-084; spec 0.9 DEC-93, 94 y 103; ADR-004 §1 y §2.
// El alcance es `app/` y `tests/Fixtures/Modules`; las sondas del 0.7 (`tests/Fixtures/Models`) quedan fuera (DEC-103).

/** @return list<class-string<Model>> modelos sometidos a la regla */
function auditableCandidates(): array
{
    return eloquentModelsIn(array_values(array_filter(
        phpFilesUnder(base_path('app'), base_path('tests/Fixtures/Modules')),
        fn (string $file) => ! str_starts_with($file, base_path('app/Support').'/'),
    )));
}

/**
 * @param  list<class-string<Model>|Model>  $models
 * @return list<string>
 */
function auditContractViolations(array $models, ?string $connection = null): array
{
    $registry = app(AuditRegistry::class);
    $violations = [];
    foreach ($models as $class) {
        $model = is_string($class) ? new $class : $class;
        $name = $model::class;
        if (! $model instanceof Auditable) {
            $violations[] = "{$name}: no implementa Auditable";

            continue;
        }
        if (! in_array(RecordsAudit::class, class_uses_recursive($model), true)) {
            $violations[] = "{$name}: no usa RecordsAudit";
        }
        try {
            $registry->aliasFor($model);
        } catch (Throwable) {
            $violations[] = "{$name}: sin alias en el registro";
        }

        $columns = array_column(DB::connection($connection)->select(
            'select attname from pg_attribute where attrelid = ?::regclass and attnum > 0 and not attisdropped',
            [$model->getTable()],
        ), 'attname');
        $expected = array_diff($columns, AuditChanges::excluded($model));
        $policy = $model->auditValuePolicy();
        foreach (array_diff($expected, array_keys($policy)) as $column) {
            $violations[] = "{$name}: columna {$column} sin política";
        }
        foreach (array_diff(array_keys($policy), $expected) as $column) {
            $violations[] = "{$name}: política de {$column}, que no es una columna auditable";
        }
        foreach (array_diff($model->sensitiveAttributes(), $columns) as $attribute) {
            $violations[] = "{$name}: el atributo sensible {$attribute} no es una columna de la tabla";
        }
        foreach (AuditChanges::sensitiveViolations($model) as $violation) {
            $violations[] = "{$name}: {$violation}";
        }
        foreach ($policy as $column => $value) {
            if (! $value instanceof AuditValue) {
                $violations[] = "{$name}: la política de {$column} no es valor ni oculto";
            }
        }
    }

    return $violations;
}

it('REQ-CORE-084 · INV-003 · todo modelo de organización de app/ y de los módulos de fixtures es Auditable, con alias y con la política de exactamente sus columnas', function () {
    $models = auditableCandidates();

    expect($models)->toContain(AuditItem::class, AuditLine::class)   // no es un verde vacío
        ->and(auditContractViolations($models))->toBe([]);
});

it('REQ-CORE-084 · una columna nueva sin política se detecta', function () {
    ProbeData::ownerSandbox(function () {
        DB::statement('alter table audit_probe_items add column extra text');

        expect(auditContractViolations([AuditItem::class], 'pgsql_owner'))->toBe([AuditItem::class.': columna extra sin política']);
    });
});

it('REQ-CORE-084 · el detector rechaza un modelo sin Auditable, sin alias o con la política incompleta (control)', function () {
    $bare = new class extends OrganizationModel
    {
        protected $table = 'audit_probe_items';
    };
    $partial = new class extends OrganizationModel implements Auditable
    {
        use RecordsAudit;

        protected $table = 'audit_probe_items';

        public function auditValuePolicy(): array
        {
            return ['name' => AuditValue::Valor, 'inexistente' => AuditValue::Oculto];
        }

        public function sensitiveAttributes(): array
        {
            return [];
        }
    };

    expect(auditContractViolations([$bare]))->toHaveCount(1)
        ->and(implode(' ', auditContractViolations([$partial])))
        ->toContain('sin alias')->toContain('columna note sin política')->toContain('política de inexistente');
});

it('REQ-CORE-084 · INV-008 · un atributo sensible sin política oculto, sin cast encrypted o que no es columna se rechaza, en el test y al escribir (control)', function () {
    $make = fn (AuditValue $policy, array $casts, string $attribute = 'note') => new class($policy, $casts, $attribute) extends OrganizationModel implements Auditable
    {
        use RecordsAudit;

        protected $table = 'audit_probe_items';

        public function __construct(private AuditValue $policy = AuditValue::Oculto, private array $castMap = [], private string $attribute = 'note')
        {
            parent::__construct();
        }

        public function getCasts()
        {
            return $this->castMap;
        }

        public function auditValuePolicy(): array
        {
            return ['name' => AuditValue::Valor, 'note' => $this->policy, 'api_token' => AuditValue::Oculto, 'quantity' => AuditValue::Valor,
                'status' => AuditValue::Valor, 'sensitive_note' => AuditValue::Oculto, 'deleted_at' => AuditValue::Valor];
        }

        public function sensitiveAttributes(): array
        {
            return [$this->attribute];
        }
    };

    $asValue = $make(AuditValue::Valor, ['note' => 'encrypted']);
    $noCast = $make(AuditValue::Oculto, []);
    $notColumn = $make(AuditValue::Oculto, ['fantasma' => 'encrypted'], 'fantasma');
    $good = $make(AuditValue::Oculto, ['note' => 'encrypted']);

    expect(implode(' ', auditContractViolations([$asValue])))->toContain('no tiene la política oculto')
        ->and(implode(' ', auditContractViolations([$noCast])))->toContain('no tiene el cast encrypted')
        ->and(implode(' ', auditContractViolations([$notColumn])))->toContain('fantasma no es una columna')->toContain('no está en auditValuePolicy')
        ->and(AuditChanges::sensitiveViolations($good))->toBe([]);

    // Al escribir: el gancho previo lo impide (falla en cerrado, INV-008).
    expect(fn () => inOrganization(OrganizationData::ORG_A, fn () => $asValue->forceFill(['name' => 'x'])->save()))->toThrow(InvalidAuditData::class)
        ->and(fn () => inOrganization(OrganizationData::ORG_A, fn () => $noCast->forceFill(['name' => 'x'])->save()))->toThrow(InvalidAuditData::class);
});

it('REQ-CORE-084 · el morph map es estricto y se deriva del registro: auditable_type es el alias, nunca la clase (DEC-94)', function () {
    expect(Relation::requiresMorphMap())->toBeTrue()
        ->and(Relation::getMorphedModel('fixture_item'))->toBe(AuditItem::class)
        ->and((new AuditItem)->getMorphClass())->toBe('fixture_item')
        ->and(fn () => (new ProbeParent)->getMorphClass())->toThrow(ClassMorphViolationException::class);

    // Una tabla sin modelo tiene alias igualmente (ADR-004 §1).
    expect(app(AuditRegistry::class)->aliasForTable('roles'))->toBe('role');
});

it('REQ-CORE-084 · el registro rechaza un alias mal formado, repetido o cambiado, y un evento o clave de context fuera de formato', function (Closure $register) {
    expect(fn () => $register(new AuditRegistry(['types' => ['users' => 'user']])))->toThrow(InvalidArgumentException::class);
})->with([
    'alias con mayúsculas' => [fn (AuditRegistry $r) => $r->registerType('x', 'Alias')],
    'alias con nombre de clase' => [fn (AuditRegistry $r) => $r->registerType('x', 'App\\X')],
    'alias repetido' => [fn (AuditRegistry $r) => $r->registerType('x', 'user')],
    'alias cambiado' => [fn (AuditRegistry $r) => $r->registerType('users', 'account')],
    'evento con texto libre' => [fn (AuditRegistry $r) => $r->registerEvent('Se borró')],
    'tipo de context inventado' => [fn (AuditRegistry $r) => $r->registerEvent('fic.x', ['note' => 'text'])],
    'origin declarado por un evento' => [fn (AuditRegistry $r) => $r->registerEvent('fic.x', ['origin' => 'code'])],
]);
