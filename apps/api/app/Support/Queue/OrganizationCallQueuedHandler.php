<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Support\Audit\AuditExecution;
use App\Support\Database\PlatformConnectionGuard;
use App\Support\Organization\OrganizationContext;
use Closure;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\CallQueuedHandler;
use Throwable;

/**
 * Gancho del worker (ADR-002 §7.3, DEC-39 A, REQ-CORE-011, 039, 040).
 *
 * Sustituye en el contenedor a `Illuminate\Queue\CallQueuedHandler`, por el que pasan los jobs propios, los listeners,
 * los correos, las notificaciones y las closures en cola, y ENVUELVE `call()` y `failed()` en `runFor()` con el
 * `organization_id` del payload. Así las escrituras del job, el borrado de su fila de `jobs` y la liberación del
 * bloqueo único (que ocurren dentro de `call()`) van en la MISMA transacción y con el prefijo de caché de la
 * organización; si el job lanza, `runFor()` revierte antes de que el worker registre el fallo; y `failed()` corre con
 * contexto. Los eventos del worker no sirven para esto en Laravel 13: la fila se borra y el fallo se registra antes de
 * `JobExceptionOccurred` (spec, DEC-39).
 *
 * Contrato: un trabajo de organización sin `organization_id` (entero positivo) falla SIN deserializar ni ejecutar y
 * SIN reintentos (no se libera: se marca fallido y se borra de `jobs`). Un trabajo de la lista cerrada
 * `organizations.platform_jobs` corre sin contexto.
 *
 * Riesgo asumido: acoplamiento a una clase interna del framework; lo vigilan los tests de REQ-CORE-011, 039 y 040 en
 * cada subida de Laravel.
 */
final class OrganizationCallQueuedHandler extends CallQueuedHandler
{
    public function __construct(
        Dispatcher $dispatcher,
        Container $container,
        private readonly OrganizationContext $context,
        private readonly PlatformConnectionGuard $guard,
    ) {
        parent::__construct($dispatcher, $container);
    }

    /** @param  array<string, mixed>  $data */
    public function call(Job $job, array $data): void
    {
        $this->audited($job, function () use ($job, $data): void {
            try {
                $this->callWithContract($job, $data);
            } catch (QueueContractViolation $violation) {
                JobContract::reject($job, $violation);   // sin reintentos
            }
        });
    }

    /**
     * Tras deserializar, la clase real debe ser la que dice `commandName`: de ese nombre (editable en el payload) depende
     * tratar el trabajo como de plataforma, sin contexto (sec B6).
     *
     * @param  array<string, mixed>  $data
     */
    protected function getCommand(array $data)
    {
        $command = parent::getCommand($data);
        $name = $data['commandName'] ?? null;

        if (is_object($command) && ! $command instanceof \__PHP_Incomplete_Class && is_string($name) && $command::class !== $name) {
            throw QueueContractViolation::commandMismatch();
        }

        return $command;
    }

    /**
     * La transacción se comprueba nada más terminar `handle()`: lo que `call()` hace después (bloqueo único, cadena,
     * borrado de la fila) también usa la base de datos y, abortada, fallaría con un error opaco y con el trabajo marcado
     * como borrado, sin liberarlo. Así sigue el camino normal de un trabajo que lanza (issue #95).
     */
    protected function dispatchThroughMiddleware(Job $job, $command)
    {
        $result = parent::dispatchThroughMiddleware($job, $command);

        if ($this->context->hasContext()) {
            $this->context->assertTransactionUsable();
        }

        return $result;
    }

    /** @param  array<string, mixed>  $data */
    private function callWithContract(Job $job, array $data): void
    {
        if (self::isPlatformJob($data)) {
            parent::call($job, $data);   // sin contexto (ADR-002 §7.2)

            return;
        }

        $organizationId = self::organizationIdOf($job);
        if ($organizationId === null) {
            JobContract::reject($job, QueueContractViolation::missingOrganization());

            return;
        }

        $this->guard->enterOrganizationJob();

        try {
            $this->context->runFor($organizationId, function () use ($job, $data): void {
                parent::call($job, $data);
            });
        } finally {
            $this->guard->leaveOrganizationJob();
        }
    }

    /** @param  array<string, mixed>  $data */
    public function failed(array $data, $e, string $uuid, ?Job $job = null): void
    {
        $this->audited($job, function () use ($data, $e, $uuid, $job): void {
            $this->failedWithContract($data, $e, $uuid, $job);
        });
    }

    /** @param  array<string, mixed>  $data */
    private function failedWithContract(array $data, mixed $e, string $uuid, ?Job $job): void
    {
        if (self::isPlatformJob($data)) {
            try {
                parent::failed($data, $e, $uuid, $job);
            } catch (QueueContractViolation) {
                // el comando no es el que dice el payload: no se ejecuta su failed()
            }

            return;
        }

        $organizationId = $job === null ? null : self::organizationIdOf($job);
        if ($organizationId === null) {
            return;   // contrato incumplido: ni se deserializa ni se ejecuta el failed() del job (REQ-CORE-040)
        }

        $this->guard->enterOrganizationJob();

        try {
            $this->context->runFor($organizationId, function () use ($data, $e, $uuid, $job): void {
                parent::failed($data, $e, $uuid, $job);
            });
        } catch (QueueContractViolation) {
            return;   // el comando no es el que dice el payload: no se ejecuta su failed()
        } catch (Throwable $failure) {
            // Un failed() que lanza no debe impedir que el worker registre el fallo original en failed_jobs.
            report($failure);
        } finally {
            $this->guard->leaveOrganizationJob();
        }
    }

    /**
     * Actor y correlación estampados al encolar, durante el trabajo (ADR-004 §6).
     *
     * @param  Closure(): void  $callback
     */
    private function audited(?Job $job, Closure $callback): void
    {
        $payload = $job?->payload() ?? [];

        $this->container->make(AuditExecution::class)->runJob(
            $payload[OrganizationPayload::ACTOR_KEY] ?? null,
            $payload[OrganizationPayload::REQUEST_KEY] ?? null,
            $callback,
        );
    }

    /** Un trabajo es de plataforma si y solo si la clase de su comando está en la lista cerrada (DEC-35). */
    /** @param  array<string, mixed>  $data */
    private static function isPlatformJob(array $data): bool
    {
        $name = $data['commandName'] ?? null;

        return is_string($name) && in_array($name, (array) config('organizations.platform_jobs', []), true);
    }

    /** `organization_id` del primer nivel del payload: solo un entero positivo vale; todo lo demás es «sin organización». */
    private static function organizationIdOf(Job $job): ?int
    {
        $value = $job->payload()['organization_id'] ?? null;

        return is_int($value) && $value > 0 ? $value : null;
    }
}
