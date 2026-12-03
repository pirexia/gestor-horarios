<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use ReflectionProperty;
use Tests\Fixtures\Queue\ProbeJobLog;
use Tests\Support\ProbeData;

/**
 * Harness de los tests del worker (spec DEC-40): worker REAL en el proceso del test, cola `database` real, sin
 * `Queue::fake`. `phpunit.xml` no cambia (la suite sigue en `sync`); aquí se activa `database` dentro del test.
 *
 * Solo para `tests/Feature/CoreCommitted/Queue/` (sin transacción exterior: `runFor()` confirma de verdad y el nivel de
 * transacción base es 0, necesario para REQ-CORE-038). Antes y después de cada test se vacían `jobs`, `job_batches` y
 * `failed_jobs` como `horarios_owner`; `failed_jobs` se lee con `pgsql_platform` (`horarios_app` solo puede insertar).
 * SIN paralelismo, igual que {@see RefreshesDatabaseCommitted}.
 *
 * Trampa verificada: `WorkCommand` registra sus listeners UNA vez por proceso PHP (`$hasRegisteredListeners`, estática);
 * en el segundo test la aplicación nueva no los tendría y nada se insertaría en `failed_jobs`. Se restablece con
 * `WorkCommand::flushState()` al preparar cada test (una vez por aplicación: dos veces en la misma duplicaría los listeners); el test de control lo comprueba.
 */
trait RunsQueueWorker
{
    protected function setUpRunsQueueWorker(): void
    {
        config(['queue.default' => 'database']);
        $this->routeCommandEvents();
        WorkCommand::flushState();   // la aplicación del test es nueva y el estado estático del comando viene del test anterior
        ProbeJobLog::reset();
        $this->truncateQueueTables();
        ProbeData::seedOrganizations();
        $this->beforeApplicationDestroyed(function (): void {
            $this->truncateQueueTables();
            ProbeJobLog::reset();
        });
    }

    /**
     * En una ejecución de tests Laravel NO reenvía los eventos de Symfony (`CommandStarting` y `CommandFinished`) a los de
     * Laravel (`runningUnitTests()`), pero en `php artisan` sí, y de ellos depende `PlatformQueueMaintenance` (DEC-37). Se
     * reenvían y se rehace la aplicación de consola, como en un proceso real.
     */
    private function routeCommandEvents(): void
    {
        $kernel = $this->app->make(Kernel::class);
        $kernel->rerouteSymfonyCommandEvents();
        (new ReflectionProperty($kernel, 'artisan'))->setValue($kernel, null);
    }

    public function truncateQueueTables(): void
    {
        $owner = DB::connection('pgsql_owner');
        $owner->statement("set lock_timeout = '5s'");
        $owner->statement('truncate jobs, job_batches, failed_jobs restart identity');
    }

    /** Ejecuta el comando real `queue:work` hasta vaciar la cola (modo demonio: emite `Looping`). Devuelve el código de salida. */
    public function runWorker(int $tries = 1): int
    {
        return Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => $tries]);
    }

    /** @return list<object> filas de `failed_jobs` (lectura con plataforma: `horarios_app` solo inserta) */
    public function failedJobs(): array
    {
        return DB::connection('pgsql_platform')->select('select * from failed_jobs order by id');
    }

    /** @return list<object> */
    public function pendingJobs(): array
    {
        return DB::select('select * from jobs order by id');
    }
}
