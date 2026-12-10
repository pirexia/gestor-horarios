<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * Auditoría de las operaciones de instancia (spec 0.9 §5.1; ADR-004 §3; REQ-CORE-085 a 087): el gancho previo valida y
 * arma el testigo; el constructor, con él, prepara la fila, ejecuta la sentencia de negocio y la inserta.
 */
final class ModelAudit
{
    public function __construct(
        private readonly AuditRecorder $recorder,
        private readonly AuditRegistry $registry,
    ) {}

    /** Gancho previo: no escribe nada. */
    public function arm(Model&Auditable $model, AuditOperation $operation): void
    {
        $this->assertSensitiveContract($model);
        $this->recorder->assertWritable($model->getConnection()->getName());
        $this->registry->aliasFor($model);

        $columns = match ($operation) {
            AuditOperation::Create => array_keys($model->getAttributes()),
            AuditOperation::Update => array_keys($model->getDirty()),
            default => [],
        };
        foreach (array_diff($columns, AuditChanges::excluded($model)) as $column) {
            AuditChanges::policyOf($model, (string) $column);
        }

        AuditTokens::arm($model, $operation);
    }

    /** @var array<class-string, true> clases cuyo contrato de atributos sensibles ya se comprobó */
    private static array $sensitiveChecked = [];

    /** INV-008: un atributo sensible sin política `oculto` o sin cast `encrypted` impide escribir el modelo. */
    private function assertSensitiveContract(Model&Auditable $model): void
    {
        if (isset(self::$sensitiveChecked[$model::class])) {
            return;
        }
        $violations = AuditChanges::sensitiveViolations($model);
        if ($violations !== []) {
            throw new InvalidAuditData("Contrato de atributos sensibles incumplido en «{$model->getTable()}»: ".implode('; ', $violations).'.');
        }
        self::$sensitiveChecked[$model::class] = true;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  Closure(): mixed  $statement  `insertGetId` devuelve el identificador; `insert`, un booleano
     */
    public function insert(Model&Auditable $model, array $values, Closure $statement): mixed
    {
        $entry = $this->prepare($model, 'created', AuditChanges::created($model, $values));

        $result = $statement();

        if ($result !== false) {
            $id = is_bool($result) ? ($values[$model->getKeyName()] ?? null) : $result;
            $this->recorder->write($entry, (int) $id);
        }

        return $result;
    }

    /**
     * `update` de una instancia: modificación, borrado lógico o restauración, según el testigo.
     *
     * @param  array<string, mixed>  $values
     * @param  Closure(): int  $statement
     */
    public function update(Model&Auditable $model, AuditOperation $operation, array $values, Closure $statement): int
    {
        $deletedAt = method_exists($model, 'getDeletedAtColumn') ? (string) $model->getDeletedAtColumn() : null;
        $updatedAt = $model->getUpdatedAtColumn();

        $event = match ($operation) {
            AuditOperation::Update => 'updated',
            AuditOperation::Delete => $deletedAt !== null && ($values[$deletedAt] ?? null) !== null
                && array_diff(array_keys($values), [$deletedAt, $updatedAt]) === [] ? 'deleted' : null,
            AuditOperation::Restore => $deletedAt !== null && array_key_exists($deletedAt, $values) && $values[$deletedAt] === null ? 'restored' : null,
            AuditOperation::Create => null,
        };
        if ($event === null) {
            throw UnauditedWrite::statement($model->getTable(), 'update');
        }

        $after = array_diff_key($values, [(string) $updatedAt => true]);

        // `restore()` sobre algo que no estaba borrado (un modelo recién creado no tiene cargada la columna y la escribe):
        // no se ha restaurado nada. Lo demás que cambie se registra como modificación.
        if ($event === 'restored' && ($this->before($model, [(string) $deletedAt])[(string) $deletedAt] ?? null) === null) {
            $event = 'updated';
            unset($after[(string) $deletedAt]);
        }

        return $this->change($model, $event, $after, $statement);
    }

    /**
     * `increment()` o `decrement()` de instancia: el modelo ya tiene en memoria el valor resultante.
     *
     * @param  array<string, mixed>  $columns  columnas incrementadas y adicionales (claves)
     * @param  Closure(): int  $statement
     */
    public function increment(Model&Auditable $model, array $columns, Closure $statement): int
    {
        $after = array_intersect_key($model->getAttributes(), array_diff_key($columns, [(string) $model->getUpdatedAtColumn() => true]));

        return $this->change($model, 'updated', $after, $statement);
    }

    /**
     * Borrado físico.
     *
     * @param  Closure(): mixed  $statement
     */
    public function delete(Model&Auditable $model, Closure $statement): mixed
    {
        $columns = AuditChanges::valueColumns($model);
        $entry = $this->prepare($model, 'deleted', AuditChanges::deleted($model, $this->before($model, $columns)));

        $affected = $statement();

        if ($affected > 0) {
            $this->recorder->write($entry, (int) $model->getKey());
        }

        return $affected;
    }

    /**
     * @param  array<string, mixed>  $after  sin `updated_at`: si queda vacío (*touch*), no hay fila (DEC-96)
     * @param  Closure(): int  $statement
     */
    private function change(Model&Auditable $model, string $event, array $after, Closure $statement): int
    {
        if ($after === []) {
            return $statement();
        }

        $columns = array_values(array_intersect(array_keys($after), AuditChanges::valueColumns($model)));
        $entry = $this->prepare($model, $event, AuditChanges::updated($model, $after, $this->before($model, $columns)));

        $affected = $statement();

        // Sin fila afectada no ha cambiado nada: no se registra un cambio que no ocurrió.
        if ($affected > 0) {
            $this->recorder->write($entry, (int) $model->getKey());
        }

        return $affected;
    }

    /**
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    private function before(Model $model, array $columns): array
    {
        $original = $model->getRawOriginal();
        $missing = array_values(array_filter($columns, static fn (string $column): bool => ! array_key_exists($column, $original)));

        return $missing === [] ? $original : $this->recorder->storedValues($model, $missing) + $original;
    }

    /** @param  array<string, array<string, mixed>>  $changes */
    private function prepare(Model&Auditable $model, string $event, array $changes): AuditEntry
    {
        return $this->recorder->prepare($model->getConnection()->getName(), $this->registry->aliasFor($model), $event, $changes);
    }
}
