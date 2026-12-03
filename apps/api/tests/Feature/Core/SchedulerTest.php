<?php

use App\Support\Queue\PlatformQueueMaintenance;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Facade;
use Tests\TestCase;

// Paso 0.7 · Planificador y poda (ADR-002 §7.7, DEC-36, DEC-37). Spec §11.6 y §11.10.

/** @return array<string, Event> eventos del planificador de la aplicación, por nombre (sin la tarea de sonda del TestCase) */
function scheduledTasks(): array
{
    $tasks = [];
    foreach (app(Schedule::class)->events() as $event) {
        if ($event->description !== null && $event->description !== TestCase::PROBE_SCHEDULED_TASK) {
            $tasks[$event->description] = $event;
        }
    }

    return $tasks;
}

it('REQ-CORE-014 · el planificador registra la poda de failed_jobs y la de job_batches, diarias y con la retención de la configuración (7 días por defecto)', function () {
    $tasks = scheduledTasks();

    expect(array_keys($tasks))->toEqualCanonicalizing(['queue.prune-failed', 'queue.prune-batches'])
        ->and(config('organizations.queue.retention_hours'))->toBe(168);

    foreach ($tasks as $event) {
        expect(preg_match('/^\d+ \d+ \* \* \*$/', $event->expression))->toBe(1)   // una vez al día
            ->and($event->timezone)->toBe('UTC');
    }
    expect($tasks['queue.prune-failed']->command)->toContain('queue:prune-failed')->toContain('--hours=168')
        ->and($tasks['queue.prune-batches']->command)->toContain('queue:prune-batches')->toContain('--hours=168')->toContain('--unfinished=168')->toContain('--cancelled=168');
});

it('REQ-CORE-014 · con la retención configurada a otro valor las dos tareas llevan ese valor (no hay horas escritas en el código)', function () {
    config(['organizations.queue.retention_hours' => 48]);
    // Las rutas de consola ya se cargaron con 168: se vuelven a cargar sobre un planificador nuevo.
    app()->forgetInstance(Schedule::class);
    Facade::clearResolvedInstance(Schedule::class);
    require base_path('routes/console.php');

    $tasks = scheduledTasks();

    expect($tasks['queue.prune-failed']->command)->toContain('--hours=48')->not->toContain('168')
        ->and($tasks['queue.prune-batches']->command)->toContain('--hours=48')->toContain('--unfinished=48')->toContain('--cancelled=48')->not->toContain('168');
});

it('REQ-CORE-045 · la lista cerrada de comandos de mantenimiento de colas no incluye queue:work y está fijada', function () {
    expect(PlatformQueueMaintenance::COMMANDS)->toBe([
        'queue:prune-failed', 'queue:prune-batches', 'queue:failed', 'queue:retry', 'queue:forget', 'queue:flush', 'organizations:purge-queue',
    ])->and(PlatformQueueMaintenance::COMMANDS)->not->toContain('queue:work');
});
