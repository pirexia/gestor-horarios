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
 *
 * SIN PARALELISMO sobre una base compartida: el `TRUNCATE`, el `ALTER TABLE … DISABLE ROW LEVEL SECURITY` y las filas
 * confirmadas de las organizaciones de sonda pisarían a otro proceso que use la misma base de datos (`--parallel` de
 * Pest, dos suites a la vez, la base de desarrollo). Estas pruebas exigen una base dedicada (`horarios_test`) y un solo
 * proceso. Como defensa barata, la conexión del propietario fija `lock_timeout`: ante una colisión el test falla en
 * segundos en lugar de quedarse esperando un bloqueo.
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
        $owner->statement("set lock_timeout = '5s'");   // sin paralelismo: si hay colisión, fallar pronto (db#10)
        foreach (['probe_parents', 'probe_children', 'probe_parent_links'] as $table) {
            $owner->statement("alter table {$table} enable row level security");
        }
        $owner->statement('truncate probe_parent_links, probe_children, probe_parents restart identity');
    }

    /** Desactiva RLS en las tablas de sonda (como owner). La restaura el vaciado final. */
    protected function disableProbeRls(): void
    {
        $owner = DB::connection('pgsql_owner');
        foreach (['probe_parents', 'probe_children', 'probe_parent_links'] as $table) {
            $owner->statement("alter table {$table} disable row level security");
        }
    }
}
