<?php

declare(strict_types=1);

namespace App\Support\Organization;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Servicio único del contexto de organización (ADR-002 §6.1, REQ-CORE-009 y 037).
 *
 * Una sola operación, `runFor()`, fija las dos cosas: la variable `app.organization_id` de PostgreSQL con ámbito de
 * TRANSACCIÓN (`set_config(…, true)`, equivalente a SET LOCAL, con parámetro ligado) y el prefijo de la caché
 * (`{global}:o{id}:`, `{global}:platform:` sin contexto; lo resuelve cada operación de caché, DEC-26). Al salir restaura la variable de forma explícita, también si el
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

    public const ABORTED_CATEGORY = 'organization.transaction_aborted';

    /** SQLSTATE `in_failed_sql_transaction`. */
    private const SQLSTATE_IN_FAILED_TRANSACTION = '25P02';

    private ?int $current = null;

    /** Conexión en la que `runFor()` fijó el contexto vigente: la auditoría escribe en ella (ADR-004 §4). */
    private ?string $connection = null;

    private readonly string $globalCachePrefix;

    public function __construct(private readonly Application $app)
    {
        $prefix = rtrim((string) $this->app['config']->get('cache.prefix'), ':');
        $this->globalCachePrefix = $prefix === '' ? 'horarios' : $prefix;
    }

    /**
     * Ejecuta `$callback` con la organización indicada, dentro de una transacción (o de un punto de guardado si ya
     * hay una), y restaura el contexto anterior al salir. Confirma o revierte la transacción según el resultado.
     *
     * Nunca devuelve con éxito si la transacción quedó abortada (un error SQL capturado dentro del bloque): la revierte
     * y lanza {@see TransactionAborted}. En anidamiento revierte solo hasta su punto de guardado.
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
        $previousConnection = $this->connection;
        $nested = $connection->transactionLevel() > 0;
        $previousSetting = null;

        try {
            // Dentro del try: si la lectura falla, el contexto en memoria se restaura igualmente (db#8).
            $previousSetting = $nested ? $this->readSetting($connection) : null;

            return $connection->transaction(function () use ($connection, $organizationId, $callback): mixed {
                $this->current = $organizationId;
                $this->connection = $connection->getName();
                $this->writeSetting($connection, (string) $organizationId);

                $result = $callback();
                $this->assertTransactionUsable();

                return $result;
            });
        } finally {
            $this->current = $previous;
            $this->connection = $previousConnection;

            if ($nested) {
                // Fuera de una transacción exterior no hay nada que restaurar: el valor murió con la transacción.
                try {
                    $this->writeSetting($connection, $previousSetting ?? '');
                } catch (QueryException) {
                    // Transacción exterior ya abortada al entrar (o conexión perdida): no se tapa la excepción en vuelo.
                    // No se confirma en silencio: el `runFor()` exterior lo detecta antes de confirmar.
                }
            }
        }
    }

    /**
     * Comprueba que la transacción del contexto en curso sigue admitiendo sentencias; si PostgreSQL la ha abortado,
     * lo registra y lanza. PDO no distingue una transacción abortada de una sana, así que se sondea con una consulta.
     * `runFor()` lo hace antes de confirmar; solo hace falta llamarlo aparte cuando, entre el trabajo y la salida del
     * bloque, hay sentencias que fallarían con un error menos claro (el gancho del worker).
     *
     * @throws TransactionAborted
     * @throws OrganizationContextMissing
     */
    public function assertTransactionUsable(): void
    {
        $organizationId = $this->organizationId();

        try {
            $this->app['db']->connection($this->connectionName())->select('select 1');
        } catch (QueryException $e) {
            if ((string) $e->getCode() !== self::SQLSTATE_IN_FAILED_TRANSACTION) {
                throw $e;
            }

            Log::error(self::ABORTED_CATEGORY, [
                'event.category' => self::ABORTED_CATEGORY,
                'organization_id' => $organizationId,
                'sqlstate' => self::SQLSTATE_IN_FAILED_TRANSACTION,
            ]);

            throw TransactionAborted::make();
        }
    }

    /** La organización en curso, o lanza {@see OrganizationContextMissing}. Nunca devuelve `null`. */
    public function organizationId(): int
    {
        return $this->current ?? throw OrganizationContextMissing::make();
    }

    /** Nombre de la conexión del contexto en curso, o lanza {@see OrganizationContextMissing}. */
    public function connectionName(): string
    {
        return $this->connection ?? throw OrganizationContextMissing::make();
    }

    public function hasContext(): bool
    {
        return $this->current !== null;
    }

    /**
     * Prefijo de caché vigente, con el separador final: Laravel concatena el prefijo y la clave tal cual, así que la
     * clave física es `{global}:o{id}:{clave}` (o `{global}:platform:{clave}` sin contexto). Los almacenes `redis` y
     * `database` ({@see Cache\OrganizationCacheDrivers}) lo consultan en CADA operación, también en los bloqueos, de
     * modo que un repositorio retenido por un servicio sigue al contexto vigente (DEC-26).
     */
    public function cachePrefix(): string
    {
        return $this->globalCachePrefix.':'.($this->current === null ? self::PLATFORM_SEGMENT : 'o'.$this->current).':';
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
