<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Support\Database\PlatformConnectionGuard;
use Illuminate\Bus\BatchRepository;
use Illuminate\Bus\DatabaseBatchRepository;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;

/**
 * Los comandos de mantenimiento de colas corren con la conexión de plataforma (ADR-002 §7.7, DEC-37, REQ-CORE-045 y 046).
 *
 * `horarios_app` solo inserta en `failed_jobs`: la poda, `queue:failed`, `queue:retry`, `queue:forget` y `queue:flush`
 * necesitan `horarios_platform`. Un listener de inicio de comando, con una LISTA CERRADA, apunta `queue.failed.database`
 * y `queue.batching.database` a la conexión de plataforma y descarta las instancias ya resueltas del proveedor de fallos y
 * del repositorio de lotes; al terminar (o al empezar cualquier otro comando) restaura. `queue:work` NUNCA está en la
 * lista: el worker inserta en `failed_jobs` como `horarios_app`. Solo actúa en consola; en HTTP manda la guarda de la
 * conexión de plataforma.
 */
final class PlatformQueueMaintenance
{
    /**
     * Lista cerrada. Ampliarla exige aprobación del usuario; un test la fija. `organizations:purge-queue` NO está: abre
     * la conexión de plataforma directamente y no usa el proveedor de fallos ni el repositorio de lotes.
     */
    public const COMMANDS = [
        'queue:prune-failed',
        'queue:prune-batches',
        'queue:failed',
        'queue:retry',
        'queue:forget',
        'queue:flush',
    ];

    /** @var array{failed: mixed, batching: mixed}|null configuración original mientras la conexión está desviada */
    private static ?array $original = null;

    public static function listen(Application $app): void
    {
        // Estado del proceso, no de la aplicación: cada arranque (y cada test) empieza sin desvío.
        self::$original = null;

        $events = $app['events'];

        $events->listen(CommandStarting::class, static function (CommandStarting $event) use ($app): void {
            in_array($event->command, self::COMMANDS, true) ? self::divert($app) : self::restore($app);
        });

        $events->listen(CommandFinished::class, static function () use ($app): void {
            self::restore($app);
        });
    }

    private static function divert(Application $app): void
    {
        $config = $app['config'];
        self::$original ??= ['failed' => $config->get('queue.failed.database'), 'batching' => $config->get('queue.batching.database')];

        $config->set('queue.failed.database', PlatformConnectionGuard::CONNECTION);
        $config->set('queue.batching.database', PlatformConnectionGuard::CONNECTION);
        self::forgetResolved($app);
    }

    private static function restore(Application $app): void
    {
        if (self::$original === null) {
            return;
        }

        $app['config']->set('queue.failed.database', self::$original['failed']);
        $app['config']->set('queue.batching.database', self::$original['batching']);
        self::$original = null;
        self::forgetResolved($app);
    }

    private static function forgetResolved(Application $app): void
    {
        $app->forgetInstance('queue.failer');
        $app->forgetInstance(BatchRepository::class);
        $app->forgetInstance(DatabaseBatchRepository::class);
    }
}
