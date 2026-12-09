<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Support\Queue\PlatformQueueAudit;
use App\Support\Time\Clock;
use App\Support\Time\SystemClock;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\TransactionRolledBack;

/** Cableado de la auditoría en el contenedor (ADR-004 §1, §6 y §13). */
final class AuditSupport
{
    public static function register(Application $app): void
    {
        $app->bind(Clock::class, SystemClock::class);
        $app->singleton(AuditRegistry::class, static fn (Application $app): AuditRegistry => new AuditRegistry($app['config']->get('audit', [])));
        // `scoped`: el contenedor lo vacía por petición y por trabajo.
        $app->scoped(AuditExecution::class);
        // Hasta el 1.2 no hay usuario autenticado. El resolutor de prueba lo registra solo la suite (patrón DEC-24).
        $app->bind(AuditActorResolver::class, NoAuditActorResolver::class);
    }

    public static function boot(Application $app): void
    {
        $app->make(AuditRegistry::class)->enforceMorphMap();

        $events = $app['events'];
        $events->listen(CommandStarting::class, static function (CommandStarting $event) use ($app): void {
            $app->make(AuditExecution::class)->startCommand($event->command);
        });
        // Rastro de plataforma de los comandos de colas (REQ-CORE-093): el de inicio va DESPUÉS de abrir el marco del
        // comando y el de fin DESPUÉS de cerrarlo (ver PlatformQueueAudit).
        PlatformQueueAudit::listenStarting($app);
        $events->listen(CommandFinished::class, static function () use ($app): void {
            $app->make(AuditExecution::class)->finishCommand();
        });
        PlatformQueueAudit::listenFinished($app);
        // Una reversión (también de un punto de guardado) puede llevarse la fila `read`: su testigo deja de valer.
        $events->listen(TransactionRolledBack::class, static function () use ($app): void {
            $app->make(AuditExecution::class)->forgetReads();
        });
    }
}
