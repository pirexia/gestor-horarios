<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Como {@see RefreshesDatabaseAsOwner} pero SIN la transacción exterior de RefreshDatabase.
 *
 * La transacción exterior enmascara lo que REQ-CORE-009, 037 y 053 exigen probar (el contexto debe morir con la
 * transacción, y la restauración al salir de un anidamiento debe ser explícita): con ella, `runFor()` solo abre un
 * punto de guardado y nada se confirma nunca. Aquí `runFor()` abre y confirma transacciones reales, y las filas de
 * sonda se vacían a mano (TRUNCATE como `horarios_owner`, que no pasa por RLS) antes y después de cada test. También
 * permite desactivar RLS en la tabla de sonda para aislar el scope (REQ-CORE-002, 022, 024, 051): DDL que no puede
 * convivir con una transacción abierta sobre esa tabla; se restaura siempre al terminar.
 */
trait RefreshesDatabaseCommitted
{
    use RefreshesDatabaseAsOwner;

    public function beginDatabaseTransaction()
    {
        $this->resetProbeTables();
        $this->beforeApplicationDestroyed(fn () => $this->resetProbeTables());
    }

    private function resetProbeTables(): void
    {
        $owner = DB::connection('pgsql_owner');
        foreach (['probe_parents', 'probe_children'] as $table) {
            $owner->statement("alter table {$table} enable row level security");
        }
        $owner->statement('truncate probe_children, probe_parents restart identity');
    }

    /** Desactiva RLS en las tablas de sonda (como owner). La restaura el vaciado final. */
    protected function disableProbeRls(): void
    {
        $owner = DB::connection('pgsql_owner');
        foreach (['probe_parents', 'probe_children'] as $table) {
            $owner->statement("alter table {$table} disable row level security");
        }
    }
}
