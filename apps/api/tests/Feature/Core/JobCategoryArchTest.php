<?php

use App\Support\Queue\OrganizationJob;
use App\Support\Queue\PlatformJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Attributes\Timeout;
use Tests\Fixtures\Queue\ProbeOrganizationJob;

// Paso 0.7 · Categoría de los trabajos en cola (ADR-002 §7.2, DEC-35, REQ-CORE-041). Spec §11.6 y §11.10.
//
// Toda clase propia `ShouldQueue` (job, listener, correo, notificación) implementa EXACTAMENTE una marca: `OrganizationJob`
// o `PlatformJob`. Las de plataforma están en la lista cerrada `organizations.platform_jobs` y viceversa; `PlatformJob`
// solo vale en un job (no en listeners, correos ni notificaciones, que son siempre de organización). Se recorre `app/` y
// los fixtures de la suite.

// Clases de control, fuera de los espacios de nombres que recorre el test: lo que el test debe rechazar (nunca en app/).
final class UncategorizedProbeJob implements ShouldQueue
{
    use Dispatchable, Queueable;
}

final class BothMarksProbeJob implements OrganizationJob, PlatformJob, ShouldQueue
{
    use Dispatchable, Queueable;
}

final class OutOfListPlatformProbeJob implements PlatformJob, ShouldQueue
{
    use Dispatchable, Queueable;
}

final class PlatformProbeListener implements PlatformJob, ShouldQueue {}

final class PlatformProbeMail extends Mailable implements PlatformJob, ShouldQueue {}

final class PlatformProbeNotification extends Notification implements PlatformJob, ShouldQueue {}

final class SlowProbeJob implements OrganizationJob, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $timeout = 120;
}

#[Timeout(90)]
final class SlowAttributeProbeJob implements OrganizationJob, ShouldQueue
{
    use Dispatchable, Queueable;
}

final class CompliantProbeJob implements OrganizationJob, ShouldQueue
{
    use Dispatchable, Queueable;
}

/** @return list<class-string> clases con nombre de los directorios indicados */
function queueClassesUnder(string ...$directories): array
{
    $classes = [];
    foreach ($directories as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match('/^namespace\s+([^;]+);/m', $source, $ns) && preg_match('/^(?:final\s+|abstract\s+)?(?:readonly\s+)?class\s+(\w+)/m', $source, $cls)) {
                $class = $ns[1].'\\'.$cls[1];
                if (class_exists($class)) {
                    $classes[] = $class;
                }
            }
        }
    }
    sort($classes);

    return $classes;
}

/** Un «job» es una clase despachable que no es un correo, una notificación ni un listener (DEC-35). */
function isQueueJobClass(string $class): bool
{
    return isset(class_uses_recursive($class)[Dispatchable::class])
        && ! is_subclass_of($class, Mailable::class)
        && ! is_subclass_of($class, Notification::class)
        && ! str_contains($class, '\\Listeners\\');
}

/**
 * @param  list<class-string>  $classes
 * @param  list<class-string>  $platformList
 * @return list<string>
 */
function jobCategoryViolations(array $classes, array $platformList): array
{
    $violations = [];
    foreach ($classes as $class) {
        $reflection = new ReflectionClass($class);
        if ($reflection->isInterface() || $reflection->isTrait()) {
            continue;
        }
        $queued = $reflection->implementsInterface(ShouldQueue::class);
        $organization = $reflection->implementsInterface(OrganizationJob::class);
        $platform = $reflection->implementsInterface(PlatformJob::class);

        if ($queued && $organization === $platform) {
            $violations[] = "{$class}: debe implementar exactamente una de OrganizationJob y PlatformJob";
        }
        if ($platform && ! isQueueJobClass($class)) {
            $violations[] = "{$class}: PlatformJob solo vale en una clase job, no en un listener, correo o notificación";
        }
        if ($platform && ! in_array($class, $platformList, true)) {
            $violations[] = "{$class}: declara PlatformJob y no está en organizations.platform_jobs";
        }
    }
    foreach ($platformList as $listed) {
        if (! class_exists($listed) || ! is_subclass_of($listed, PlatformJob::class)) {
            $violations[] = "{$listed}: está en organizations.platform_jobs y no existe o no implementa PlatformJob";
        }
    }
    sort($violations);

    return $violations;
}

it('REQ-CORE-041 · toda clase ShouldQueue de app/ y de los fixtures declara su categoría y las de plataforma coinciden con la lista cerrada', function () {
    $classes = queueClassesUnder(base_path('app'), base_path('tests/Fixtures'));
    $queued = array_filter($classes, fn (string $c) => is_subclass_of($c, ShouldQueue::class));

    expect($queued)->not->toBe([])                              // no es un verde vacío: los fixtures existen
        ->and(config('organizations.platform_jobs'))->not->toBe([])
        ->and(jobCategoryViolations($classes, config('organizations.platform_jobs')))->toBe([]);

    // Los envoltorios del framework (listener, correo y notificación) son siempre de organización.
    foreach ($queued as $class) {
        if (! isQueueJobClass($class)) {
            expect(is_subclass_of($class, PlatformJob::class))->toBeFalse("{$class} no puede ser de plataforma");
        }
    }
});

it('REQ-CORE-041 · el detector rechaza un job sin categoría, uno con las dos, uno de plataforma fuera de la lista y la lista con una clase que no es de plataforma', function () {
    expect(jobCategoryViolations([CompliantProbeJob::class], []))->toBe([])
        ->and(jobCategoryViolations([UncategorizedProbeJob::class], []))->toHaveCount(1)
        ->and(jobCategoryViolations([BothMarksProbeJob::class], [BothMarksProbeJob::class]))->toHaveCount(1)
        ->and(jobCategoryViolations([OutOfListPlatformProbeJob::class], []))->toHaveCount(1)
        ->and(jobCategoryViolations([], [CompliantProbeJob::class]))->toHaveCount(1)
        ->and(jobCategoryViolations([], ['App\\NoExiste']))->toHaveCount(1);
});

it('REQ-CORE-041 · PlatformJob en un listener, un correo o una notificación hace fallar el test (precisión DEC-35)', function (string $class) {
    $violations = jobCategoryViolations([$class], [$class]);   // aunque esté en la lista

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toContain('solo vale en una clase job');
})->with([PlatformProbeListener::class, PlatformProbeMail::class, PlatformProbeNotification::class]);

arch('REQ-CORE-041 · las marcas de categoría son interfaces sin métodos')
    ->expect([OrganizationJob::class, PlatformJob::class])
    ->toBeInterfaces();

arch('REQ-CORE-041 · en los fixtures de colas solo el job de plataforma de la lista implementa PlatformJob')
    ->expect('Tests\Fixtures\Queue')
    ->classes()
    ->not->toImplement(PlatformJob::class)
    ->ignoring('Tests\Fixtures\Queue\ProbePlatformJob');

arch('REQ-CORE-041 · el job de plataforma de los fixtures no es de organización')
    ->expect('Tests\Fixtures\Queue\ProbePlatformJob')
    ->not->toImplement(OrganizationJob::class)
    ->toImplement(PlatformJob::class);

/**
 * Un job cuyo `timeout` no es menor que `retry_after` de la cola sería reservado por otro worker mientras aún corre (db H6).
 *
 * @param  list<class-string>  $classes
 * @return list<string>
 */
function jobTimeoutViolations(array $classes, int $retryAfter): array
{
    $violations = [];
    foreach ($classes as $class) {
        $reflection = new ReflectionClass($class);
        if (! $reflection->implementsInterface(ShouldQueue::class) || $reflection->isAbstract()) {
            continue;
        }
        $timeout = $reflection->hasProperty('timeout') ? ($reflection->getProperty('timeout')->getDefaultValue()) : null;
        $attribute = $reflection->getAttributes(Timeout::class)[0] ?? null;
        $timeout = $attribute?->newInstance()->timeout ?? $timeout;

        if (is_int($timeout) && $timeout >= $retryAfter) {
            $violations[] = "{$class}: timeout {$timeout} no es menor que retry_after {$retryAfter}";
        }
    }

    return $violations;
}

it('REQ-CORE-011 · el timeout de todo job de app/ y de los fixtures es menor que retry_after de la cola database (db H6)', function () {
    $retryAfter = (int) config('queue.connections.database.retry_after');
    $classes = queueClassesUnder(base_path('app'), base_path('tests/Fixtures'));

    expect($retryAfter)->toBe(90)
        ->and(ProbeOrganizationJob::class)->toBeIn($classes)
        ->and(jobTimeoutViolations($classes, $retryAfter))->toBe([]);
});

it('REQ-CORE-011 · el detector de timeout rechaza el atributo y la propiedad iguales o mayores que retry_after', function () {
    expect(jobTimeoutViolations([SlowProbeJob::class, SlowAttributeProbeJob::class], 90))->toHaveCount(2)
        ->and(jobTimeoutViolations([CompliantProbeJob::class], 90))->toBe([]);
});
