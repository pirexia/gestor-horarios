<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * Comportamiento de un modelo {@see Auditable} (ADR-004 §2 y §3). Registra los ganchos previos y acota la vida de sus
 * testigos a la operación de instancia. No aporta la política de valores.
 *
 * Un oyente propio del modelo no debe devolver un valor distinto de `null`: cortaría la propagación y, sin testigo, la
 * escritura falla.
 *
 * @mixin Model
 */
trait RecordsAudit
{
    public static function bootRecordsAudit(): void
    {
        $arm = static function (AuditOperation $operation): Closure {
            return static function (Model&Auditable $model) use ($operation): void {
                app(ModelAudit::class)->arm($model, $operation);
            };
        };

        static::registerModelEvent('creating', $arm(AuditOperation::Create));
        static::registerModelEvent('deleting', $arm(AuditOperation::Delete));
        static::registerModelEvent('restoring', $arm(AuditOperation::Restore));
        static::registerModelEvent('updating', static function (Model&Auditable $model): void {
            // La restauración pasa por `save()`: su testigo prevalece sobre el `updating` interno (una sola fila).
            $deletedAt = method_exists($model, 'getDeletedAtColumn') ? (string) $model->getDeletedAtColumn() : null;
            if (AuditTokens::peek($model) === AuditOperation::Restore && $deletedAt !== null
                && $model->isDirty($deletedAt) && ($model->getAttributes()[$deletedAt] ?? null) === null) {
                return;
            }

            app(ModelAudit::class)->arm($model, AuditOperation::Update);
        });
    }

    /**
     * @param  array<string, mixed>  $options
     * @return bool
     */
    public function save(array $options = [])
    {
        return AuditTokens::around($this, fn () => parent::save($options));
    }

    /** @return bool|null */
    public function delete()
    {
        return AuditTokens::around($this, fn () => parent::delete());
    }

    /**
     * `performInsertOrIgnore()` escribe por el query builder base, sin pasar por el constructor: no se puede auditar.
     *
     * @param  array<string, mixed>  $options
     * @param  array<int, string>|string|null  $uniqueBy
     */
    public function saveOrIgnore(array $options = [], array|string|null $uniqueBy = null): never
    {
        throw UnauditedWrite::statement($this->getTable(), 'saveOrIgnore');
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     * @param  string  $method
     * @return int|false
     */
    protected function incrementOrDecrement($column, $amount, $extra, $method)
    {
        return AuditTokens::around($this, fn () => parent::incrementOrDecrement($column, $amount, $extra, $method));
    }

    /**
     * @param  array<string, float|int>  $columns
     * @param  array<string, mixed>  $extra
     * @return int|false
     */
    protected function incrementOrDecrementEach(array $columns, array $extra, string $method)
    {
        return AuditTokens::around($this, fn () => parent::incrementOrDecrementEach($columns, $extra, $method));
    }
}
