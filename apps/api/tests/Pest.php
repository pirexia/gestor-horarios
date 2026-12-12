<?php

use App\Support\Organization\OrganizationContext;
use Illuminate\Database\Eloquent\Model;
use Tests\Concerns\RefreshesDatabaseAsOwner;
use Tests\Concerns\RefreshesDatabaseCommitted;
use Tests\Concerns\RunsQueueWorker;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

// Pruebas de aislamiento (ADR-002 §9): PostgreSQL real, migraciones como horarios_owner, test como horarios_app.
pest()->use(RefreshesDatabaseAsOwner::class)->in('Feature/Core');

// Tests de módulo (`tests/Feature/<Modulo>/`, spec 0.10 R-06, REQ-CORE-910): el mismo PostgreSQL real que `Feature/Core`, con
// migraciones como horarios_owner y suite como horarios_app. Se aplica a CADA directorio de `Feature` que no sea de los dos
// del núcleo, para que un módulo nuevo lo reciba sin tocar este fichero: sin esto, su test de aislamiento pasaría sin RLS.
foreach (glob(__DIR__.'/Feature/*', GLOB_ONLYDIR) ?: [] as $moduleTests) {
    if (! in_array(basename($moduleTests), ['Core', 'CoreCommitted'], true)) {
        pest()->use(RefreshesDatabaseAsOwner::class)->in($moduleTests);
    }
}

// Pruebas que necesitan transacciones REALES (sin la exterior de RefreshDatabase) o RLS desactivada (spec §6.1, §12.1).
pest()->use(RefreshesDatabaseCommitted::class)->in('Feature/CoreCommitted');

// Worker real en el proceso con la cola `database` (DEC-40): además de las transacciones reales, vacía las tablas de colas.
pest()->use(RunsQueueWorker::class)->in('Feature/CoreCommitted/Queue');

/** Ayudante de test (REQ-CORE-053): actúa como la organización indicada y deja el contexto como estaba. */
function inOrganization(int $organizationId, Closure $callback): mixed
{
    return app(OrganizationContext::class)->runFor($organizationId, $callback);
}

/** @return list<string> */
function phpFilesUnder(string ...$directories): array
{
    $files = [];
    foreach ($directories as $directory) {
        if (! is_dir($directory)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
    }
    sort($files);

    return $files;
}

/** Cada fichero del conjunto que contenga el patrón (rutas relativas). @return list<string> */
function filesMatching(array $files, string $pattern): array
{
    return array_values(array_map(
        fn (string $f) => str_replace(base_path().'/', '', $f),
        array_filter($files, fn (string $f) => preg_match($pattern, (string) file_get_contents($f)) === 1),
    ));
}

/**
 * Clases Eloquent NO abstractas declaradas en los ficheros dados. Reconoce `final`, `readonly` y `abstract` en cualquier
 * orden (las abstractas base se saltan: no se instancian).
 *
 * @param  list<string>  $files
 * @return list<class-string<Model>>
 */
function eloquentModelsIn(array $files): array
{
    $models = [];
    foreach ($files as $file) {
        $source = (string) file_get_contents($file);
        if (preg_match('/^namespace\s+([^;]+);/m', $source, $ns) && preg_match('/^(?:(?:final|readonly|abstract)\s+)*class\s+(\w+)/m', $source, $cls)) {
            $class = $ns[1].'\\'.$cls[1];
            if (class_exists($class) && is_subclass_of($class, Model::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $models[] = $class;
            }
        }
    }

    return $models;
}
