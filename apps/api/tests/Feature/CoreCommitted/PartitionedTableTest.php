<?php

use App\Support\Database\OrganizationSchema;
use App\Support\Organization\OrganizationContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProbeData;

// Paso 0.8 · Tablas particionadas del ayudante (INV-001, INV-015; DEC-51; REQ-CORE-079): aislamiento ejercido como
// horarios_app sobre datos confirmados de dos organizaciones, y bloqueo que toma `partition()` sobre el padre.

const PART_TABLE = 'audit_probe_committed';

/** Crea (confirmada) la tabla particionada con dos particiones anuales, ejecuta el bloque y la borra siempre. */
function withPartitionedProbe(Closure $callback): void
{
    $asOwner = function (Closure $ddl): void {
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_owner');
        try {
            DB::transaction($ddl);
        } finally {
            DB::setDefaultConnection($previous);
        }
    };

    $asOwner(function (): void {
        OrganizationSchema::createPartitioned(PART_TABLE, 'probe_organizations', 'occurred_at', function (Blueprint $table) {
            $table->timestampTz('occurred_at');
            $table->text('event');
        });
        OrganizationSchema::partition(PART_TABLE, PART_TABLE.'_2026', '2026-01-01 00:00:00+00', '2027-01-01 00:00:00+00');
        OrganizationSchema::partition(PART_TABLE, PART_TABLE.'_2027', '2027-01-01 00:00:00+00', '2028-01-01 00:00:00+00');
    });

    try {
        $callback();
    } finally {
        $asOwner(fn () => OrganizationSchema::drop(PART_TABLE));
    }
}

it('REQ-CORE-079 · como horarios_app, la tabla particionada y cada partición solo muestran y admiten filas de la organización en curso', function () {
    ProbeData::seedOrganizations();

    withPartitionedProbe(function () {
        $context = app(OrganizationContext::class);
        $partition = PART_TABLE.'_2026';

        foreach ([ProbeData::ORG_A => 'a', ProbeData::ORG_B => 'b'] as $organization => $event) {
            $context->runFor($organization, fn () => DB::table(PART_TABLE)->insert(['occurred_at' => '2026-06-01 00:00:00+00', 'event' => $event]));
        }

        $seen = fn (string $table): array => array_column(DB::select("select event from {$table} order by event"), 'event');
        $rejected = function (Closure $insert): string {
            try {
                app(OrganizationContext::class)->runFor(ProbeData::ORG_A, $insert);

                return 'ok';
            } catch (QueryException $e) {
                return (string) $e->errorInfo[0];
            }
        };

        foreach ([PART_TABLE, $partition] as $table) {   // (a) padre y (c) acceso directo a la partición
            expect($context->runFor(ProbeData::ORG_A, fn () => $seen($table)))->toBe(['a'], "{$table} con contexto A")
                ->and($context->runFor(ProbeData::ORG_B, fn () => $seen($table)))->toBe(['b'], "{$table} con contexto B");

            // (b) WITH CHECK: con contexto A no se inserta una fila de B.
            expect($rejected(fn () => DB::table($table)->insert(['organization_id' => ProbeData::ORG_B, 'occurred_at' => '2026-07-01 00:00:00+00', 'event' => 'intruso'])))
                ->toBe('42501', "WITH CHECK en {$table}");

            // (d) sin contexto, cero filas (y las hay: se acaban de ver con contexto).
            expect($seen($table))->toBe([], "{$table} sin contexto");
        }

        // La inserción directa en la partición con la organización en curso sí funciona (usa la identidad del padre).
        expect($rejected(fn () => DB::table($partition)->insert(['occurred_at' => '2026-08-01 00:00:00+00', 'event' => 'a2'])))->toBe('ok')
            ->and($context->runFor(ProbeData::ORG_A, fn () => DB::table(PART_TABLE)->distinct()->count('id')))->toBe(2);
    });
});

it('REQ-CORE-079 · partition() no toma ACCESS EXCLUSIVE sobre el padre (ATTACH PARTITION) y la partición queda unida con sus índices y su FK', function () {
    withPartitionedProbe(function () {
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_owner');
        DB::beginTransaction();
        try {
            OrganizationSchema::partition(PART_TABLE, PART_TABLE.'_2028', '2028-01-01 00:00:00+00', '2029-01-01 00:00:00+00');

            $modes = array_column(DB::select('select mode from pg_locks where relation = ?::regclass and pid = pg_backend_pid() and granted', [PART_TABLE]), 'mode');
            expect($modes)->toContain('ShareUpdateExclusiveLock')->not->toContain('AccessExclusiveLock');

            $partition = PART_TABLE.'_2028';
            $shape = DB::selectOne(<<<'SQL'
                select c.relispartition, c.relforcerowsecurity,
                       (select count(*) from pg_constraint where conrelid = c.oid and contype = 'f') as foreign_keys,
                       (select count(*) from pg_index x join pg_inherits h on h.inhrelid = x.indexrelid where x.indrelid = c.oid) as attached_indexes,
                       (select count(*) from pg_index where indrelid = c.oid) as indexes
                from pg_class c where c.oid = ?::regclass
                SQL, [$partition]);
            expect($shape->relispartition)->toBeTrue()
                ->and($shape->relforcerowsecurity)->toBeTrue()
                ->and($shape->foreign_keys)->toBe(1)
                ->and($shape->indexes)->toBe(2)             // PK y unicidad compuesta, sin duplicados
                ->and($shape->attached_indexes)->toBe(2);
        } finally {
            DB::rollBack();
            DB::setDefaultConnection($previous);
        }
    });
});
