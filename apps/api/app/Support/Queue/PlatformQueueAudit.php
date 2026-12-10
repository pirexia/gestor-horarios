<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Support\Audit\AuditExecution;
use App\Support\Audit\AuditSupport;
use App\Support\Audit\PlatformAuditRecorder;
use App\Support\Audit\PlatformAuditStamp;
use App\Support\Audit\PlatformAuditUnavailable;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;

/**
 * Rastro de plataforma de los comandos de colas del framework (REQ-CORE-093, DEC-115; ADR-004 §10): `queue:retry`,
 * `queue:forget`, `queue:flush` y la poda diaria. No se sobrescriben: los oyentes de inicio y fin de comando de la lista
 * cerrada {@see PlatformQueueMaintenance::COMMANDS} escriben una fila de inicio, CONFIRMADA antes de ejecutar, y una de fin
 * con recuentos. `queue:failed` es solo lectura y no se audita (lo fija un test).
 *
 * - Si la fila de inicio no se puede escribir, el oyente lanza {@see PlatformAuditUnavailable}: el núcleo de consola no
 *   ejecuta el comando y termina con código distinto de cero.
 * - Si falla la de fin, el oyente lanza igualmente: código distinto de cero y mensaje traducido. La operación ya hecha no se
 *   deshace. Si el comando falla a mitad y no llega a emitirse `CommandFinished`, queda la de inicio sin la de fin.
 * - Los recuentos son la DIFERENCIA de filas de `failed_jobs` (o de `job_batches` en la poda de lotes) antes y después:
 *   nunca se leen identificadores ni payloads. Son APROXIMADOS si hay workers u otros procesos escribiendo en esa tabla a la
 *   vez (un fallo nuevo durante la ejecución resta de lo que se contó como borrado).
 * - La organización afectada es siempre NULL: estos comandos no se limitan a una organización y no se deduce ninguna leyendo
 *   payloads.
 *
 * El orden de los oyentes importa y lo fija {@see AuditSupport::boot()}: el de inicio va DESPUÉS de que el
 * ejecutor de auditoría abra el marco del comando (correlación y origen), y el de fin DESPUÉS de que lo cierre, con lo que
 * la fila de fin usa la procedencia guardada al empezar.
 */
final class PlatformQueueAudit
{
    /** Comandos de la lista de mantenimiento que NO se auditan: solo leen. */
    public const READ_ONLY = ['queue:failed'];

    /** Comandos vetados: fallan con mensaje traducido y código distinto de cero (ver {@see Console\VetoedClearCommand}). */
    public const VETOED = ['queue:clear', 'queue:retry-batch'];

    /**
     * Resto de `queue:*`, que no tocan filas de ninguna organización: ciclo de vida del worker y señales de control por
     * caché (`work`, `listen`, `restart`, `pause`, `continue`, `resume`), lectura de tamaños (`monitor`) y generadores de
     * migraciones de desarrollo (`table`, `failed-table`, `batches-table`). Un `queue:*` nuevo debe clasificarse en una de
     * estas listas, en {@see self::EVENTS}, en {@see self::READ_ONLY} o en {@see self::VETOED}: lo exige un test.
     */
    public const HARMLESS = [
        'queue:work', 'queue:listen', 'queue:restart', 'queue:pause', 'queue:continue', 'queue:resume', 'queue:monitor',
        'queue:table', 'queue:failed-table', 'queue:batches-table',
    ];

    /**
     * Comando => [evento de inicio, evento de fin, tabla que se cuenta, prefijo de las claves de recuento].
     *
     * @var array<string, array{string, string, string, string}>
     */
    public const EVENTS = [
        'queue:retry' => ['queue.retry_started', 'queue.retry_finished', 'failed_jobs', 'failed_jobs'],
        'queue:forget' => ['queue.forget_started', 'queue.forget_finished', 'failed_jobs', 'failed_jobs'],
        'queue:flush' => ['queue.flush_started', 'queue.flush_finished', 'failed_jobs', 'failed_jobs'],
        'queue:prune-failed' => ['queue.prune_failed_started', 'queue.prune_failed_finished', 'failed_jobs', 'failed_jobs'],
        'queue:prune-batches' => ['queue.prune_batches_started', 'queue.prune_batches_finished', 'job_batches', 'job_batches'],
    ];

    /** @var list<array{command: string, finished: string, table: string, prefix: string, before: int, stamp: PlatformAuditStamp}> ejecuciones auditadas en curso */
    private static array $running = [];

    /** Registra el oyente de inicio. Lo llama {@see AuditSupport::boot()} tras el del ejecutor de auditoría. */
    public static function listenStarting(Application $app): void
    {
        self::$running = [];   // estado del proceso, no de la aplicación

        $app['events']->listen(CommandStarting::class, static function (CommandStarting $event) use ($app): void {
            $spec = self::EVENTS[(string) $event->command] ?? null;
            if ($spec === null) {
                return;
            }
            [$started, $finished, $table, $prefix] = $spec;

            $recorder = $app->make(PlatformAuditRecorder::class);
            $stamp = $recorder->stamp();
            try {
                $before = $recorder->countRows($table);
                $recorder->recordConfirmed($started, null, self::startContext($event), $stamp);
            } catch (PlatformAuditUnavailable $e) {
                // El comando no llega a empezar y no habrá `CommandFinished`: se retira el marco que abrió el ejecutor.
                $app->make(AuditExecution::class)->finishCommand();

                throw $e;
            }

            self::$running[] = ['command' => (string) $event->command, 'finished' => $finished, 'table' => $table, 'prefix' => $prefix, 'before' => $before, 'stamp' => $stamp];
        });
    }

    /** Registra el oyente de fin. Lo llama {@see AuditSupport::boot()} tras el que cierra el marco. */
    public static function listenFinished(Application $app): void
    {
        $app['events']->listen(CommandFinished::class, static function (CommandFinished $event) use ($app): void {
            $command = (string) $event->command;
            $index = null;
            foreach (array_reverse(array_keys(self::$running)) as $key) {
                if (self::$running[$key]['command'] === $command) {
                    $index = $key;

                    break;
                }
            }
            if ($index === null) {
                return;
            }
            $run = self::$running[$index];
            // Se retira también cualquier resto de una ejecución anterior que no llegó a terminar.
            self::$running = array_slice(self::$running, 0, $index);

            $recorder = $app->make(PlatformAuditRecorder::class);
            try {
                $after = $recorder->countRows($run['table']);
                $recorder->recordConfirmed($run['finished'], null, [
                    "{$run['prefix']}_before" => $run['before'],
                    "{$run['prefix']}_after" => $after,
                    "{$run['prefix']}_removed" => max(0, $run['before'] - $after),
                    'exit_code' => $event->exitCode,
                ], $run['stamp']);
            } catch (PlatformAuditUnavailable) {
                throw PlatformAuditUnavailable::atFinish();
            }
        });
    }

    /**
     * Opciones del comando que entran en la fila de inicio (solo las de la lista cerrada del evento).
     *
     * @return array<string, int>
     */
    private static function startContext(CommandStarting $event): array
    {
        if (! in_array($event->command, ['queue:prune-failed', 'queue:prune-batches'], true) || ! $event->input->hasParameterOption('--hours')) {
            return [];
        }
        $hours = $event->input->getParameterOption('--hours');

        // `--hours=168` por línea de comandos llega como texto; por `Artisan::call()`, como entero.
        return is_int($hours) || (is_string($hours) && ctype_digit($hours)) ? ['retention_hours' => (int) $hours] : [];
    }
}
