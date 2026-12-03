<?php

use App\Support\Organization\ActiveOrganizationsUnavailable;
use App\Support\Organization\PlatformActiveOrganizations;
use App\Support\Queue\PlatformQueueMaintenance;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\Process\Process;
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
        'queue:prune-failed', 'queue:prune-batches', 'queue:failed', 'queue:retry', 'queue:forget', 'queue:flush',
    ])->and(PlatformQueueMaintenance::COMMANDS)->not->toContain('queue:work')->not->toContain('organizations:purge-queue');   // la purga abre pgsql_platform directamente
});

it('REQ-CORE-014 · QUEUE_RETENTION_HOURS vacío, no numérico o 0 no da --hours=0 (borraría todo): el mínimo es 1', function (string $value, int $expected) {
    $process = new Process(
        [PHP_BINARY, '-r', 'require "vendor/autoload.php"; $c = require "config/organizations.php"; echo $c["queue"]["retention_hours"];'],
        dirname(__DIR__, 3),
        ['QUEUE_RETENTION_HOURS' => $value],
    );
    $process->mustRun();

    expect((int) $process->getOutput())->toBe($expected);
})->with([
    'vacío' => ['', 1],
    'no numérico' => ['siete', 1],
    'cero' => ['0', 1],
    'negativo' => ['-5', 1],
    'válido' => ['48', 48],
]);

/**
 * Comprueba el código de `routes/console.php` (sec M2): solo `Schedule::command` con un comando de la lista cerrada de
 * mantenimiento de colas y `Schedule::call` cuyo cuerpo reparte con `OrganizationDispatcher`. Todo lo demás (`job`, `exec`,
 * `call` suelto, comandos fuera de la lista) está prohibido. @return list<string> infracciones
 */
function consoleScheduleViolations(string $source): array
{
    $code = '';
    foreach (token_get_all($source) as $token) {
        $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1]) : $token;
    }

    $violations = [];
    foreach (explode(';', $code) as $statement) {
        if (! preg_match_all('/Schedule\s*::\s*(\w+)\s*\(\s*([\'"][^\'"]*[\'"])?/', $statement, $calls, PREG_SET_ORDER)) {
            continue;
        }
        foreach ($calls as $call) {
            $violation = match ($call[1]) {
                'command' => in_array(trim($call[2] ?? '', '\'"'), PlatformQueueMaintenance::COMMANDS, true) ? null : 'Schedule::command fuera de la lista cerrada: '.($call[2] ?? '?'),
                'call' => str_contains($statement, 'OrganizationDispatcher') ? null : 'Schedule::call sin OrganizationDispatcher',
                default => "Schedule::{$call[1]} prohibido",
            };
            if ($violation !== null) {
                $violations[] = $violation;
            }
        }
        if (preg_match('/->\s*(exec|job|call)\s*\(/', $statement)) {
            $violations[] = 'encadenado prohibido (exec/job/call)';
        }
    }

    return $violations;
}

it('REQ-CORE-014 · routes/console.php solo programa comandos de la lista cerrada de colas y repartos con OrganizationDispatcher (sec M2)', function () {
    expect(consoleScheduleViolations((string) file_get_contents(base_path('routes/console.php'))))->toBe([]);
});

it('REQ-CORE-014 · el detector de routes/console.php rechaza job, exec, call suelto y comandos fuera de la lista', function (string $code) {
    expect(consoleScheduleViolations('<?php '.$code))->not->toBe([]);
})->with([
    'job' => ['Schedule::job(new App\\Jobs\\X);'],
    'exec' => ["Schedule::exec('rm -rf /');"],
    'call suelto' => ['Schedule::call(fn () => 1)->daily();'],
    'comando fuera de la lista' => ["Schedule::command('migrate:fresh')->daily();"],
    'encadenado exec' => ["Schedule::command('queue:prune-failed')->exec('x');"],
]);

it('REQ-CORE-014 · el detector admite los comandos de la lista y el reparto con OrganizationDispatcher', function () {
    expect(consoleScheduleViolations("<?php Schedule::command('queue:prune-failed', ['--hours' => 1])->daily(); Schedule::call(fn () => app(OrganizationDispatcher::class)->dispatchForEach(fn () => 1));"))->toBe([]);
});

it('REQ-CORE-010 · el enumerador exige el rol horarios_platform con BYPASSRLS y sin superusuario: otro rol con el atributo, o un superusuario, no valen', function (string $role, bool $bypass, bool $super, bool $accepted) {
    $connection = Mockery::mock(ConnectionInterface::class);
    $connection->shouldReceive('selectOne')->andReturn((object) ['rolname' => $role, 'rolbypassrls' => $bypass, 'rolsuper' => $super]);
    $db = Mockery::mock(DatabaseManager::class);
    $db->shouldReceive('connection')->with('pgsql_platform')->andReturn($connection);
    $enumerator = new class($db) extends PlatformActiveOrganizations
    {
        protected function enumerate(ConnectionInterface $platform): array
        {
            return [2, 1];
        }
    };

    if ($accepted) {
        expect($enumerator->ids())->toBe([1, 2]);
    } else {
        expect(fn () => $enumerator->ids())->toThrow(ActiveOrganizationsUnavailable::class);
    }
})->with([
    'plataforma con BYPASSRLS' => ['horarios_platform', true, false, true],
    'sin BYPASSRLS' => ['horarios_platform', false, false, false],
    'otro rol con BYPASSRLS' => ['otro_rol', true, false, false],
    'superusuario con el nombre' => ['horarios_platform', true, true, false],
]);
