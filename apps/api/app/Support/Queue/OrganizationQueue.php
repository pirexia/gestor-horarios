<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Support\Audit\AuditExecution;
use App\Support\Database\PlatformConnectionGuard;
use App\Support\Organization\OrganizationContext;
use App\Support\Queue\Console\VetoedClearCommand;
use App\Support\Queue\Console\VetoedRetryBatchCommand;
use App\Support\Queue\Failed\SanitizingFailedJobProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\Console\ClearCommand;
use Illuminate\Queue\Console\RetryBatchCommand;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\Jobs\JobName;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Cableado de las colas por organización (ADR-002 §7, DEC-35 a DEC-41).
 *
 *  - Estampado de `organization_id` en el payload (REQ-CORE-042).
 *  - Manejador de la cola que aplica el contrato y envuelve el trabajo en `runFor()` (DEC-39 A).
 *  - `JobProcessing`: un trabajo cuyo manejador no es el de la cola de Laravel (encolado en crudo) falla sin ejecutarse.
 *  - `Looping`: contexto, ejecución de auditoría o transacción residuales antes del siguiente trabajo -> el worker se detiene LANZANDO la
 *    excepción (devolver `false` solo pausaría el worker, y quedaría vivo con estado sucio).
 *  - `JobAttempted`: se purga la conexión de plataforma para que un trabajo no herede la conexión de otro (DEC-41).
 *  - Proveedor de fallos que sanea `exception` (DEC-38).
 *  - Comandos de mantenimiento de colas con la conexión de plataforma ({@see PlatformQueueMaintenance}, DEC-37).
 */
final class OrganizationQueue
{
    public const RESIDUAL_CATEGORY = 'queue.worker.residual_context';

    public static function register(Application $app): void
    {
        // Comandos vetados: borran o reencolan entre organizaciones sin rastro de plataforma (REQ-CORE-093, DEC-115).
        $app->extend(ClearCommand::class, static fn (): ClearCommand => new VetoedClearCommand);
        $app->extend(RetryBatchCommand::class, static fn (): RetryBatchCommand => new VetoedRetryBatchCommand);

        $app->bind(CallQueuedHandler::class, OrganizationCallQueuedHandler::class);

        $app->extend('queue.failer', static function (mixed $provider, Application $app): mixed {
            if (! $provider instanceof DatabaseUuidFailedJobProvider) {
                return $provider;
            }

            $config = $app['config']['queue.failed'];

            return new SanitizingFailedJobProvider($app['db'], $config['database'], $config['table'], $app['config']);
        });
    }

    public static function boot(Application $app): void
    {
        OrganizationPayload::register();
        PlatformQueueMaintenance::listen($app);

        $events = $app['events'];

        $events->listen(JobProcessing::class, static function (JobProcessing $event) use ($app): void {
            [$handler] = JobName::parse($event->job->payload()['job'] ?? '');
            if ($handler !== CallQueuedHandler::class) {
                JobContract::reject($event->job, QueueContractViolation::rawHandler());

                return;
            }

            // Si alguien rebinda el manejador, ningún trabajo corre sin el contrato (fallo en cerrado).
            // @phpstan-ignore instanceof.alwaysTrue (Larastan lee el bind de register(); en ejecución alguien puede rebindarlo)
            if (! $app->make(CallQueuedHandler::class) instanceof OrganizationCallQueuedHandler) {
                JobContract::reject($event->job, QueueContractViolation::handlerNotReplaced());
            }
        });

        $events->listen(Looping::class, static function () use ($app): void {
            if ($app->make(OrganizationContext::class)->hasContext() || $app->make(AuditExecution::class)->inJob()
                || DB::connection()->transactionLevel() > 0) {
                Log::critical(self::RESIDUAL_CATEGORY, ['event.category' => self::RESIDUAL_CATEGORY]);

                throw ResidualOrganizationContext::make();
            }
        });

        $events->listen(JobAttempted::class, static function () use ($app): void {
            PlatformConnectionGuard::purgeAll($app->make(DatabaseManager::class));
        });
    }
}
