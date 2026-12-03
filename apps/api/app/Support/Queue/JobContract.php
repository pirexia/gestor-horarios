<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Aplicación del contrato de colas (ADR-002 §7.2): fallar en cerrado, sin ejecutar ni reintentar. */
final class JobContract
{
    public const VIOLATION_CATEGORY = 'queue.job.contract_violation';

    /**
     * Marca el trabajo como fallido y lo borra de `jobs` (nunca se libera: sin reintentos, aunque el worker corra con
     * `--tries=3`), y emite `JobFailed` para que `failed_jobs` lo registre (saneado). No resuelve ni instancia el
     * manejador del payload: un trabajo encolado en crudo no llega a ejecutar nada. El registro lleva solo el
     * identificador del trabajo y la cola, nunca el payload.
     */
    public static function reject(Job $job, Throwable $reason): void
    {
        Log::error(self::VIOLATION_CATEGORY, [
            'event.category' => self::VIOLATION_CATEGORY,
            'job_uuid' => $job->uuid(),
            'queue' => $job->getQueue(),
            'reason' => $reason::class,
        ]);

        $job->markAsFailed();
        $job->delete();

        app('events')->dispatch(new JobFailed($job->getConnectionName(), $job, $reason));
    }
}
