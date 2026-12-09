<?php

use App\Support\Audit\PlatformAuditOrigin;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Tareas programadas (ADR-002 §7.7, DEC-36 y DEC-37, REQ-CORE-014)
|--------------------------------------------------------------------------
|
| Poda diaria de las colas con los comandos del framework. Corren con la conexión de plataforma a través de la lista
| cerrada de `App\Support\Queue\PlatformQueueMaintenance`. La retención sale de `organizations.queue.retention_hours`
| (168 h por defecto). La hora (UTC) no es normativa. Las tareas por organización se despachan con
| `App\Support\Queue\OrganizationDispatcher`, desde el proceso del planificador, nunca con un job de plataforma repartidor.
|
| Rastro de plataforma (0.9, REQ-CORE-093, PA-01): cada tarea de comando de colas se marca con `before()` como lanzada por el
| planificador (el subproceso hereda la marca por `__LARAVEL_CONTEXT`); su fila lleva actor `sistema`, y la misma orden a mano
| en el contenedor, `consola`. Una tarea nueva con un comando de la lista auditada debe llevar el mismo `before()`.
|
*/
$retentionHours = (int) config('organizations.queue.retention_hours');

Schedule::command('queue:prune-failed', ['--hours' => $retentionHours])
    ->name('queue.prune-failed')
    ->before(PlatformAuditOrigin::markScheduler(...))
    ->dailyAt('03:00')
    ->timezone('UTC');

Schedule::command('queue:prune-batches', ['--hours' => $retentionHours, '--unfinished' => $retentionHours, '--cancelled' => $retentionHours])
    ->name('queue.prune-batches')
    ->before(PlatformAuditOrigin::markScheduler(...))
    ->dailyAt('03:10')
    ->timezone('UTC');
