<?php

use App\Support\Audit\AuditExecution;
use App\Support\Audit\AuditRegistry;
use App\Support\Audit\InvalidAuditData;
use App\Support\Audit\PlatformAuditOrigin;
use App\Support\Audit\PlatformAuditRecorder;
use App\Support\Audit\PlatformAuditUnavailable;
use App\Support\Organization\DatabaseOrganizationResolver;
use App\Support\Organization\OrganizationResolver;
use App\Support\Queue\PlatformQueueAudit;
use App\Support\Queue\PlatformQueueMaintenance;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Concerns\RunsQueueWorker;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;

// Paso 0.9 (entrega 3) · INV-003 · Rastro de plataforma y operaciones de colas, con transacciones REALES y el worker real.
// REQ-CORE-093; spec 0.9 §5.6, DEC-111 y DEC-115; ADR-004 §10. Plantilla: CoreCommitted/Queue/PruneAndPurgeTest.
// Organizaciones y trabajos sintéticos; las filas del rastro se leen como `horarios_owner` (ningún rol de la aplicación lee).

uses(RunsQueueWorker::class);

const PAL_A = ProbeData::ORG_A;
const PAL_B = ProbeData::ORG_B;
const PAL_COLUMNS = 'occurred_at, actor_type, actor_os_user, actor_host, event, affected_organization_id, context, request_id';

beforeEach(function () {
    DB::connection('pgsql_owner')->statement('truncate platform_audit_logs');
    // Ante cualquier fallo del test, el rastro vuelve a tener su privilegio y queda vacío.
    $this->beforeApplicationDestroyed(function (): void {
        palGrantInsert();
        DB::connection('pgsql_owner')->statement('truncate platform_audit_logs');
        OrganizationData::purge();
    });
});

/** @return list<array<string, mixed>> filas del rastro, en orden de inserción, con `context` decodificado */
function palRows(): array
{
    return DB::connection('pgsql_owner')->table('platform_audit_logs')->orderBy('id')->get()->map(function (object $row): array {
        $row = (array) $row;
        $row['context'] = $row['context'] === null ? null : json_decode($row['context'], true);
        if (is_array($row['context'])) {
            ksort($row['context']);
        }

        return $row;
    })->all();
}

/** @return list<string> */
function palEvents(): array
{
    return array_column(palRows(), 'event');
}

function palRevokeInsert(): void
{
    DB::connection('pgsql_owner')->statement('revoke insert ('.PAL_COLUMNS.') on platform_audit_logs from horarios_platform');
}

function palGrantInsert(): void
{
    DB::connection('pgsql_owner')->statement('grant insert ('.PAL_COLUMNS.') on platform_audit_logs to horarios_platform');
}

/** Siembra un trabajo fallido con un centinela en el payload y devuelve su uuid. */
function palFailedJob(int $organizationId = PAL_A): string
{
    $uuid = (string) Str::uuid();
    DB::connection('pgsql_owner')->table('failed_jobs')->insert([
        'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default',
        'payload' => json_encode(['uuid' => $uuid, 'organization_id' => $organizationId, 'secreto' => ProbeData::SENTINEL_A]),
        'exception' => 'prueba', 'failed_at' => now()->subDays(8),
    ]);

    return $uuid;
}

function palPendingJob(int $organizationId, bool $reserved = false): void
{
    DB::connection('pgsql_owner')->table('jobs')->insert([
        'queue' => 'default', 'payload' => json_encode(['uuid' => (string) Str::uuid(), 'organization_id' => $organizationId, 'secreto' => ProbeData::SENTINEL_A]),
        'attempts' => 0, 'reserved_at' => $reserved ? time() : null, 'available_at' => time(), 'created_at' => time(),
    ]);
}

function palFailedCount(): int
{
    return DB::connection('pgsql_owner')->table('failed_jobs')->count();
}

/** La organización A real, con el estado dado, y el resolutor real (la sonda solo conoce `probe_organizations`). */
function palRealOrganization(string $status): string
{
    OrganizationData::purge();
    OrganizationData::create(PAL_A, 'activa');
    // Las transiciones válidas las impone un disparador: `en_purga` solo se alcanza desde `archivada`.
    foreach ($status === 'en_purga' ? ['archivada', 'en_purga'] : ($status === 'activa' ? [] : [$status]) as $step) {
        OrganizationData::setStatus(PAL_A, $step);
    }
    app()->bind(OrganizationResolver::class, DatabaseOrganizationResolver::class);

    return OrganizationData::publicId(PAL_A);
}

/**
 * Ejecuta un comando de artisan como PROCESO real (otro intérprete) y devuelve [código de salida, salida]. Sin eventos
 * reenviados en `testing`, y el almacén de caché «array» no se admite fuera de la suite: igual que PruneAndPurgeTest.
 *
 * @param  array<string, string>  $env
 */
function palArtisan(string $command, array $env = []): array
{
    $process = Process::fromShellCommandline('php artisan '.$command, base_path());
    $process->setEnv(['APP_ENV' => 'local', 'CACHE_STORE' => 'redis'] + $env);
    $process->run();

    return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
}

// ---------------------------------------------------------------------------------------------------------------------
// Purga por organización (spec §5.6.2)
// ---------------------------------------------------------------------------------------------------------------------

it('REQ-CORE-093 · INV-003 · la purga deja queue.purge_started y queue.purge_finished con la organización afectada, en cualquier estado, y sin payloads', function (string $status) {
    $publicId = palRealOrganization($status);
    palPendingJob(PAL_A);
    palPendingJob(PAL_A, reserved: true);
    palPendingJob(PAL_B);
    palFailedJob(PAL_A);

    expect(Artisan::call('organizations:purge-queue', ['--organization' => $publicId, '--force' => true]))->toBe(0);

    $rows = palRows();
    expect(array_column($rows, 'event'))->toBe(['queue.purge_started', 'queue.purge_finished'])
        ->and(array_column($rows, 'affected_organization_id'))->toBe([PAL_A, PAL_A])
        ->and(array_column($rows, 'actor_type'))->toBe(['consola', 'consola'])
        ->and($rows[0]['actor_os_user'])->not->toBe('')->and($rows[0]['actor_host'])->not->toBe('')
        ->and($rows[0]['request_id'])->toMatch('/^[0-7][0-9a-hjkmnp-tv-z]{25}$/')->toBe($rows[1]['request_id'])
        ->and($rows[0]['context'])->toBe(['command' => 'organizations:purge-queue', 'include_reserved' => false, 'origin' => 'console'])
        ->and($rows[1]['context'])->toBe([
            'command' => 'organizations:purge-queue', 'failed_jobs_deleted' => 1, 'include_reserved' => false, 'jobs_deleted' => 1,
            'origin' => 'console', 'reserved_skipped' => 1, 'unattributable' => 0,
        ])
        ->and($rows[0]['created_at'])->not->toBeNull()
        // Solo contadores: ni el centinela del payload ni identificadores de trabajos.
        ->and(json_encode($rows))->not->toContain(ProbeData::SENTINEL_A)->not->toContain('uuid');
})->with(['activa', 'archivada', 'en_purga']);

it('REQ-CORE-093 · INV-003 · la fila de inicio está CONFIRMADA (visible desde otra conexión) antes del primer borrado', function () {
    $publicId = palRealOrganization('activa');
    palPendingJob(PAL_A);
    palFailedJob(PAL_A);

    $visibleAtFirstDelete = null;
    $order = [];
    DB::connection('pgsql_platform')->listen(function (QueryExecuted $query) use (&$visibleAtFirstDelete, &$order): void {
        if (str_starts_with($query->sql, 'insert into "platform_audit_logs"')) {
            $order[] = 'insert';
        }
        if (str_starts_with($query->sql, 'delete from') && $visibleAtFirstDelete === null) {
            $order[] = 'delete';
            // Otra conexión (el propietario) solo la ve si la plataforma la confirmó.
            $visibleAtFirstDelete = DB::connection('pgsql_owner')->table('platform_audit_logs')->where('event', 'queue.purge_started')->count();
        }
    });

    Artisan::call('organizations:purge-queue', ['--organization' => $publicId, '--force' => true]);

    expect($visibleAtFirstDelete)->toBe(1)
        ->and($order[0])->toBe('insert')
        ->and(array_search('delete', $order, true))->toBeGreaterThan(0);
});

it('REQ-CORE-093 · INV-003 · sin INSERT en el rastro la purga termina con código distinto de cero y no borra nada, sin valores ligados en la salida ni en el registro', function () {
    $publicId = palRealOrganization('activa');
    palPendingJob(PAL_A);
    palFailedJob(PAL_A);
    palRevokeInsert();
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        $logged[] = $message;
    });

    $exit = Artisan::call('organizations:purge-queue', ['--organization' => $publicId, '--force' => true]);
    $output = Artisan::output();

    expect($exit)->not->toBe(0)
        ->and(DB::connection('pgsql_owner')->table('jobs')->count())->toBe(1)
        ->and(palFailedCount())->toBe(1)
        ->and(palRows())->toBe([])
        ->and($output)->toContain(__('audit.console.platform_trail_unavailable'))
        ->and($output)->not->toContain('SQLSTATE')->not->toContain('insert into')->not->toContain(PlatformAuditRecorder::host());

    $failure = collect($logged)->first(fn ($m) => $m->message === PlatformAuditRecorder::FAILED_CATEGORY);
    expect($failure->context)->toBe(['event.category' => 'audit.write_failed', 'trail' => 'platform', 'exception' => QueryException::class, 'sqlstate' => '42501']);
});

it('REQ-CORE-093 · si la purga falla a mitad queda la fila de inicio sin la de fin', function () {
    $publicId = palRealOrganization('activa');
    palPendingJob(PAL_A);
    DB::connection('pgsql_platform')->listen(function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'delete from')) {
            throw new RuntimeException('fallo forzado a mitad de la purga');
        }
    });

    expect(fn () => Artisan::call('organizations:purge-queue', ['--organization' => $publicId, '--force' => true]))->toThrow(RuntimeException::class);

    expect(palEvents())->toBe(['queue.purge_started']);
});

it('REQ-CORE-093 · si falla la fila de fin, la purga termina con código distinto de cero, mensaje traducido y registro estructurado; lo borrado no se deshace', function () {
    $publicId = palRealOrganization('activa');
    palPendingJob(PAL_A);
    $revoked = false;
    DB::connection('pgsql_platform')->listen(function (QueryExecuted $query) use (&$revoked): void {
        if (! $revoked && str_starts_with($query->sql, 'delete from')) {
            $revoked = true;
            palRevokeInsert();   // la fila de inicio ya está; la de fin no podrá escribirse
        }
    });
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        $logged[] = $message->message;
    });

    $exit = Artisan::call('organizations:purge-queue', ['--organization' => $publicId, '--force' => true]);

    expect($exit)->not->toBe(0)
        ->and(DB::connection('pgsql_owner')->table('jobs')->count())->toBe(0)   // la operación ya hecha no se deshace
        ->and(palEvents())->toBe(['queue.purge_started'])
        ->and(Artisan::output())->toContain(__('audit.console.platform_trail_finish_failed'))
        ->and($logged)->toContain('audit.write_failed');
});

// ---------------------------------------------------------------------------------------------------------------------
// queue:retry, queue:forget, queue:flush y la poda (spec §5.6.3 y §5.6.4)
// ---------------------------------------------------------------------------------------------------------------------

it('REQ-CORE-093 · INV-003 · queue:retry, queue:forget, queue:flush y la poda dejan su fila de inicio y de fin con recuentos, sin identificadores ni payloads', function (string $command, array $arguments, string $started, string $finished, int $removed) {
    $uuids = [palFailedJob(), palFailedJob(), palFailedJob()];
    // Un lote terminado hace tiempo, para la poda de lotes.
    DB::connection('pgsql_owner')->table('job_batches')->insert([
        'id' => 'lote-viejo', 'name' => 'lote', 'total_jobs' => 1, 'pending_jobs' => 0, 'failed_jobs' => 0, 'failed_job_ids' => '[]',
        'created_at' => now()->subDays(9)->getTimestamp(), 'finished_at' => now()->subDays(8)->getTimestamp(),
    ]);
    if ($command === 'queue:forget') {
        $arguments = ['id' => $uuids[0]];
    }
    if ($command === 'queue:retry') {
        $arguments = ['id' => [$uuids[0], $uuids[1]]];
    }

    expect(Artisan::call($command, $arguments))->toBe(0);

    $rows = palRows();
    $isBatch = $command === 'queue:prune-batches';
    $subject = $isBatch ? 'job_batches' : 'failed_jobs';
    expect(array_column($rows, 'event'))->toBe([$started, $finished])
        ->and(array_column($rows, 'affected_organization_id'))->toBe([null, null])   // no se deduce ninguna organización de los trabajos
        ->and(array_column($rows, 'actor_type'))->toBe(['consola', 'consola'])
        ->and($rows[0]['request_id'])->toBe($rows[1]['request_id'])
        ->and($rows[0]['request_id'])->toMatch('/^[0-7][0-9a-hjkmnp-tv-z]{25}$/')
        ->and($rows[0]['actor_os_user'])->not->toBe('')
        ->and($rows[1]['context'])->toMatchArray([
            "{$subject}_before" => $isBatch ? 1 : 3,
            "{$subject}_after" => ($isBatch ? 1 : 3) - $removed,
            "{$subject}_removed" => $removed,
            'exit_code' => 0, 'command' => $command, 'origin' => 'console',
        ])
        ->and($rows[0]['context'])->toMatchArray(['command' => $command, 'origin' => 'console'])
        ->and(json_encode($rows))->not->toContain(ProbeData::SENTINEL_A)->not->toContain($uuids[0])->not->toContain($uuids[1])->not->toContain('lote-viejo');
})->with([
    'queue:retry' => ['queue:retry', [], 'queue.retry_started', 'queue.retry_finished', 2],
    'queue:forget' => ['queue:forget', [], 'queue.forget_started', 'queue.forget_finished', 1],
    'queue:flush' => ['queue:flush', [], 'queue.flush_started', 'queue.flush_finished', 3],
    'queue:prune-failed' => ['queue:prune-failed', ['--hours' => 168], 'queue.prune_failed_started', 'queue.prune_failed_finished', 3],
    'queue:prune-batches' => ['queue:prune-batches', ['--hours' => 168], 'queue.prune_batches_started', 'queue.prune_batches_finished', 1],
]);

it('REQ-CORE-093 · la poda anota en la fila de inicio las horas de retención', function () {
    palFailedJob();

    Artisan::call('queue:prune-failed', ['--hours' => 168]);

    expect(palRows()[0]['context'])->toMatchArray(['retention_hours' => 168]);
});

it('REQ-CORE-093 · queue:failed es solo lectura y no se audita; la lista cerrada de mantenimiento está clasificada entera', function () {
    palFailedJob();

    expect(Artisan::call('queue:failed'))->toBe(0)
        ->and(palRows())->toBe([]);

    // Cada comando de la lista cerrada se audita o es de solo lectura, y nada más.
    expect([...array_keys(PlatformQueueAudit::EVENTS), ...PlatformQueueAudit::READ_ONLY])->toEqualCanonicalizing(PlatformQueueMaintenance::COMMANDS)
        ->and(PlatformQueueAudit::READ_ONLY)->toBe(['queue:failed']);
    // Y cada evento está en el registro cerrado de plataforma.
    foreach (PlatformQueueAudit::EVENTS as [$started, $finished]) {
        expect(app(AuditRegistry::class)->platformContextKeys($started))->not->toBeNull()
            ->and(app(AuditRegistry::class)->platformContextKeys($finished))->not->toBeNull();
    }
});

it('REQ-CORE-093 · INV-003 · si la fila de inicio no se puede escribir, el comando no se ejecuta (y el marco de ejecución no queda abierto)', function (string $command, array $arguments) {
    palFailedJob();
    palFailedJob();
    palRevokeInsert();

    expect(fn () => Artisan::call($command, $arguments))->toThrow(PlatformAuditUnavailable::class, __('audit.console.platform_trail_unavailable'));

    // Ni borró ni reencoló: `queue:flush` y la poda habrían vaciado la tabla.
    expect(palFailedCount())->toBe(2)
        ->and(palRows())->toBe([]);
    palGrantInsert();

    // El siguiente comando ve un marco limpio: el de auditoría que abrió el que falló se retiró.
    expect(Artisan::call('queue:flush'))->toBe(0)
        ->and(palEvents())->toBe(['queue.flush_started', 'queue.flush_finished'])
        ->and(palRows()[0]['context'])->toMatchArray(['command' => 'queue:flush']);
})->with([
    'queue:flush' => ['queue:flush', []],
    'queue:prune-failed' => ['queue:prune-failed', ['--hours' => 168]],
    'queue:prune-batches' => ['queue:prune-batches', ['--hours' => 168]],
    'queue:forget' => ['queue:forget', ['id' => 'no-importa']],
    'queue:retry' => ['queue:retry', ['id' => ['no-importa']]],
]);

it('REQ-CORE-093 · como proceso real, sin INSERT en el rastro el comando termina con código distinto de cero, mensaje traducido y sin borrar', function () {
    palFailedJob();
    palRevokeInsert();

    [$exit, $output] = palArtisan('queue:flush');

    expect($exit)->not->toBe(0)
        ->and($output)->toContain('platform_audit_logs')
        ->and($output)->not->toContain('SQLSTATE')->not->toContain(ProbeData::SENTINEL_A)
        ->and(palFailedCount())->toBe(1);
});

it('REQ-CORE-093 · si falla la fila de fin, el comando lanza con mensaje traducido y la operación ya hecha no se deshace', function () {
    palFailedJob();
    palFailedJob();
    $revoked = false;
    DB::connection('pgsql_platform')->listen(function (QueryExecuted $query) use (&$revoked): void {
        if (! $revoked && str_starts_with($query->sql, 'delete from')) {
            $revoked = true;
            palRevokeInsert();
        }
    });
    Log::spy();

    expect(fn () => Artisan::call('queue:flush'))->toThrow(PlatformAuditUnavailable::class, __('audit.console.platform_trail_finish_failed'));

    expect(palFailedCount())->toBe(0)
        ->and(palEvents())->toBe(['queue.flush_started']);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message) => $message === 'audit.write_failed')->once();
});

it('REQ-CORE-093 · si el comando lanza una excepción a mitad, CommandFinished se emite con su código de salida y queda la fila de fin; una excepción en el inicio impide ejecutarlo', function () {
    palFailedJob();
    $this->app->extend('queue.failer', fn () => throw new RuntimeException('fallo forzado del proveedor de fallos'));

    expect(fn () => Artisan::call('queue:prune-failed', ['--hours' => 168]))->toThrow(RuntimeException::class);

    // Comprobado, no supuesto: ante una excepción del comando Symfony emite igualmente el evento de fin.
    expect(palEvents())->toBe(['queue.prune_failed_started', 'queue.prune_failed_finished'])
        ->and(palRows()[1]['context']['exit_code'])->not->toBe(0)
        ->and(palRows()[1]['context'])->toMatchArray(['failed_jobs_before' => 1, 'failed_jobs_after' => 1, 'failed_jobs_removed' => 0]);
});

// ---------------------------------------------------------------------------------------------------------------------
// Actor: consola o planificador (spec §5.6.5; PA-01)
// ---------------------------------------------------------------------------------------------------------------------

it('REQ-CORE-093 · PA-01 · la poda que lanza el planificador (subproceso de schedule:test) deja actor sistema y origen scheduler; la misma orden a mano, consola', function (string $task, string $manual, string $event) {
    palFailedJob();

    // `schedule:test` identifica la tarea por su línea de comando sin `php artisan`, no por su nombre: la tarea del
    // planificador y la orden manual tienen la misma línea, y la tarea tiene que existir tal cual.
    $scheduledEvent = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === $task);
    expect(trim(str_replace(Application::phpBinary().' '.Application::artisanBinary(), '', $scheduledEvent->command)))->toBe($manual);

    [$exit, $output] = palArtisan('schedule:test --name='.escapeshellarg($manual));
    expect($exit)->toBe(0, $output);
    $scheduled = palRows();

    DB::connection('pgsql_owner')->statement('truncate platform_audit_logs');
    [$manualExit, $manualOutput] = palArtisan($manual);
    expect($manualExit)->toBe(0, $manualOutput);
    $byHand = palRows();

    expect(array_column($scheduled, 'event'))->toBe(["queue.{$event}_started", "queue.{$event}_finished"])
        ->and(array_column($scheduled, 'actor_type'))->toBe(['sistema', 'sistema'])
        ->and($scheduled[0]['context']['origin'])->toBe('scheduler')
        ->and(array_column($byHand, 'actor_type'))->toBe(['consola', 'consola'])
        ->and($byHand[0]['context']['origin'])->toBe('console')
        ->and($scheduled[0]['actor_os_user'])->not->toBe('');
})->with([
    'poda de fallidos' => ['queue.prune-failed', 'queue:prune-failed --hours=168', 'prune_failed'],
    'poda de lotes' => ['queue.prune-batches', 'queue:prune-batches --hours=168 --unfinished=168 --cancelled=168', 'prune_batches'],
]);

it('REQ-CORE-093 · PA-01 · el ejecutor de auditoría de organización marca el origen scheduler cuando el proceso lo hereda del planificador', function () {
    $execution = app(AuditExecution::class);

    Context::addHidden('audit.origin', 'scheduler');
    $execution->startCommand('queue:prune-failed');
    expect($execution->origin())->toBe('scheduler');
    $execution->finishCommand();

    Context::flush();
    $execution->startCommand('queue:prune-failed');
    expect($execution->origin())->toBe('console')
        ->and(PlatformAuditOrigin::isScheduler())->toBeFalse();
    $execution->finishCommand();
});

// ---------------------------------------------------------------------------------------------------------------------
// Lista cerrada de eventos y de claves de context (DEC-97)
// ---------------------------------------------------------------------------------------------------------------------

it('REQ-CORE-093 · INV-003 · el rastro solo admite eventos del registro y las claves cerradas de su context: nada de identificadores, payloads ni texto libre', function (string $event, array $context) {
    expect(fn () => app(PlatformAuditRecorder::class)->recordConfirmed($event, PAL_A, $context))->toThrow(InvalidAuditData::class)
        ->and(palRows())->toBe([]);
})->with([
    'evento fuera del registro' => ['queue.inventado', []],
    'evento de organización' => ['created', []],
    'identificador de trabajo' => ['queue.purge_started', ['job_id' => 'x']],
    'payload' => ['queue.purge_finished', ['payload' => '{"secreto":"x"}']],
    'valor de otro tipo en una clave admitida' => ['queue.purge_started', ['include_reserved' => 'sí']],
    'origin impuesto por el llamante' => ['queue.purge_started', ['origin' => 'scheduler']],
    'texto libre en un entero' => ['queue.retry_finished', ['failed_jobs_before' => 'muchos']],
]);

it('REQ-CORE-093 · el rastro se confirma fuera de una transacción: dentro de una abierta de la conexión de plataforma se rechaza y no escribe', function () {
    $platform = DB::connection('pgsql_platform');
    $platform->beginTransaction();

    try {
        expect(fn () => app(PlatformAuditRecorder::class)->recordConfirmed('queue.flush_started'))->toThrow(PlatformAuditUnavailable::class);
    } finally {
        $platform->rollBack();
    }

    expect(palRows())->toBe([]);
});

it('REQ-CORE-093 · el registro de eventos de plataforma es exactamente el aprobado y ninguno admite claves libres', function () {
    $registry = app(AuditRegistry::class);
    $events = array_keys(config('audit.platform_events'));

    expect($events)->toBe([
        'queue.purge_started', 'queue.purge_finished', 'queue.retry_started', 'queue.retry_finished', 'queue.forget_started',
        'queue.forget_finished', 'queue.flush_started', 'queue.flush_finished', 'queue.prune_failed_started',
        'queue.prune_failed_finished', 'queue.prune_batches_started', 'queue.prune_batches_finished',
    ]);
    foreach ($events as $event) {
        foreach ($registry->platformContextKeys($event) as $key => $type) {
            expect($type)->toBeIn(['int', 'bool'])->and($key)->not->toContain('id')->not->toContain('payload');
        }
    }
});

it('REQ-CORE-093 · INV-003 · todo comando queue:* registrado está clasificado: auditado, de solo lectura, vetado o inocuo (un queue:* nuevo sin clasificar falla)', function () {
    $registered = collect(array_keys(Artisan::all()))->filter(fn (string $name) => str_starts_with($name, 'queue:'))->values()->all();
    $classified = [...array_keys(PlatformQueueAudit::EVENTS), ...PlatformQueueAudit::READ_ONLY, ...PlatformQueueAudit::VETOED, ...PlatformQueueAudit::HARMLESS];

    expect($registered)->toContain('queue:clear', 'queue:flush', 'queue:work')
        ->and(array_diff($registered, $classified))->toBe([], 'queue:* sin clasificar en PlatformQueueAudit')
        ->and(array_diff($classified, $registered))->toBe([], 'clasificado pero no registrado')
        ->and(count($classified))->toBe(count(array_unique($classified)), 'un comando en dos clasificaciones');
    // El alias `queue:resume` figura como comando del framework, no como el mismo que `queue:continue`.
});

it('REQ-CORE-093 · INV-003 · los comandos queue:* vetados fallan con código distinto de cero y mensaje traducido, y no borran ni reencolan nada', function (string $command, string $alternative) {
    palFailedJob();
    palPendingJob(PAL_A);

    foreach (['es', 'en', 'pt_PT'] as $locale) {
        app()->setLocale($locale);
        $exit = Artisan::call($command, $command === 'queue:clear' ? ['--force' => true] : ['id' => ['x']]);

        expect($exit)->not->toBe(0)
            ->and(Artisan::output())->toContain(__('audit.console.queue_command_vetoed', ['command' => $command, 'alternative' => $alternative]))
            ->toContain($alternative);
    }
    app()->setLocale('es');

    expect(DB::connection('pgsql_owner')->table('jobs')->count())->toBe(1)
        ->and(palFailedCount())->toBe(1)
        ->and(palRows())->toBe([]);
    DB::connection('pgsql_owner')->table('jobs')->delete();

    // Como proceso real.
    [$exit, $output] = palArtisan($command.($command === 'queue:clear' ? ' --force' : ''));
    expect($exit)->not->toBe(0)->and($output)->toContain($alternative);
})->with([
    'queue:clear' => ['queue:clear', 'organizations:purge-queue'],
    'queue:retry-batch' => ['queue:retry-batch', 'queue:retry'],
]);
