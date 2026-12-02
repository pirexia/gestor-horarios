<?php

declare(strict_types=1);

namespace App\Support\Organization;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;

/**
 * Servicio único del contexto de organización (ADR-002 §6.1, REQ-CORE-009 y 037).
 *
 * Una sola operación, `runFor()`, fija las dos cosas: la variable `app.organization_id` de PostgreSQL con ámbito de
 * TRANSACCIÓN (`set_config(…, true)`, equivalente a SET LOCAL, con parámetro ligado) y el prefijo de la caché
 * (`{global}:o{id}:`, `{global}:platform:` sin contexto). Al salir restaura AMBAS de forma explícita, también si el
 * bloque lanza y en anidamiento: un SET LOCAL dentro de un punto de guardado liberado sigue vigente hasta que acaba
 * la transacción exterior (caso de los tests con RefreshDatabase y de un `runFor()` anidado).
 *
 * El contexto no se hereda: está en memoria del servicio solo durante el bloque, y en PostgreSQL muere con la
 * transacción. Sin contexto, `organizationId()` lanza {@see OrganizationContextMissing}; nunca devuelve `null`.
 */
final class OrganizationContext
{
    public const SETTING = 'app.organization_id';

    public const PLATFORM_SEGMENT = 'platform';

    private ?int $current = null;

    private readonly string $globalCachePrefix;

    public function __construct(private readonly Application $app)
    {
        $prefix = rtrim((string) $this->app['config']->get('cache.prefix'), ':');
        $this->globalCachePrefix = $prefix === '' ? 'horarios' : $prefix;
        $this->applyCachePrefix();
    }

    /**
     * Ejecuta `$callback` con la organización indicada, dentro de una transacción (o de un punto de guardado si ya
     * hay una), y restaura el contexto anterior al salir. Confirma o revierte la transacción según el resultado.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runFor(int $organizationId, Closure $callback): mixed
    {
        /** @var Connection $connection */
        $connection = $this->app['db']->connection();
        $previous = $this->current;
        $nested = $connection->transactionLevel() > 0;
        $previousSetting = $nested ? $this->readSetting($connection) : null;

        try {
            return $connection->transaction(function () use ($connection, $organizationId, $callback): mixed {
                $this->current = $organizationId;
                $this->applyCachePrefix();
                $this->writeSetting($connection, (string) $organizationId);

                return $callback();
            });
        } finally {
            $this->current = $previous;
            $this->applyCachePrefix();

            if ($nested) {
                // Fuera de una transacción exterior no hay nada que restaurar: el valor murió con la transacción.
                try {
                    $this->writeSetting($connection, $previousSetting ?? '');
                } catch (QueryException) {
                    // Transacción exterior abortada: la conexión no admite consultas y ya no sirve para negocio.
                }
            }
        }
    }

    /** La organización en curso, o lanza {@see OrganizationContextMissing}. Nunca devuelve `null`. */
    public function organizationId(): int
    {
        return $this->current ?? throw OrganizationContextMissing::make();
    }

    public function hasContext(): bool
    {
        return $this->current !== null;
    }

    /**
     * Prefijo de caché vigente, con el separador final: Laravel concatena el prefijo y la clave tal cual, así que la
     * clave física es `{global}:o{id}:{clave}` (o `{global}:platform:{clave}` sin contexto).
     */
    public function cachePrefix(): string
    {
        return $this->globalCachePrefix.':'.($this->current === null ? self::PLATFORM_SEGMENT : 'o'.$this->current).':';
    }

    /**
     * Los almacenes de caché guardan su prefijo al resolverse (ADR-002 §8): al cambiar de organización se
     * descartan los ya resueltos, y también el repositorio por defecto (`cache.store`) que usan los bloqueos.
     */
    private function applyCachePrefix(): void
    {
        $prefix = $this->cachePrefix();
        $config = $this->app['config'];

        if ($config->get('cache.prefix') === $prefix) {
            return;
        }

        $config->set('cache.prefix', $prefix);
        $this->app['cache']->forgetDriver(array_keys((array) $config->get('cache.stores')));
        $this->app->forgetInstance('cache.store');
    }

    private function readSetting(Connection $connection): ?string
    {
        $row = $connection->selectOne('select current_setting(?, true) as value', [self::SETTING]);

        return $row === null || $row->value === null ? null : (string) $row->value;
    }

    private function writeSetting(Connection $connection, string $value): void
    {
        $connection->select('select set_config(?, ?, true)', [self::SETTING, $value]);
    }
}
