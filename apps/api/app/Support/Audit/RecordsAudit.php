<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * Comportamiento de un modelo {@see Auditable} (ADR-004 §2, §3 y §8). Registra los ganchos previos y acota la vida de sus
 * testigos a la operación de instancia. No aporta la política de valores.
 *
 * Los atributos sensibles no se serializan nunca y solo se leen después de {@see AuditRecorder::recordRead()} en la misma
 * petición o trabajo (DEC-100). No lo cubre lo que lee la fila en bruto: `getAttributes()`, `getRawOriginal()`, `pluck()`
 * del constructor y el query builder base.
 *
 * Un oyente propio del modelo no debe devolver un valor distinto de `null`: cortaría la propagación y, sin testigo, la
 * escritura falla.
 *
 * @mixin Model
 *
 * @phpstan-require-implements Auditable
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

    /** @return array<int, string> */
    public function getHidden()
    {
        // Por encima de la propiedad: ni `makeVisible()` ni `setHidden()` los devuelven a la serialización.
        return array_values(array_unique([...parent::getHidden(), ...$this->sensitiveAttributes()]));
    }

    /**
     * @param  string  $key
     * @return mixed
     */
    public function getAttributeValue($key)
    {
        if (in_array($key, $this->sensitiveAttributes(), true) && ! $this->sensitiveReadRecorded()) {
            throw UnrecordedSensitiveRead::attribute($this->getTable(), $key);
        }

        return parent::getAttributeValue($key);
    }

    /**
     * @param  string|null  $key
     * @param  mixed  $default
     * @return mixed
     */
    public function getOriginal($key = null, $default = null)
    {
        $sensitive = $this->sensitiveAttributes();
        if ($sensitive === [] || ($key !== null && ! in_array($key, $sensitive, true)) || $this->sensitiveReadRecorded()) {
            return parent::getOriginal($key, $default);
        }
        if ($key !== null) {
            throw UnrecordedSensitiveRead::attribute($this->getTable(), $key);
        }

        return array_diff_key(parent::getOriginal(), array_flip($sensitive));
    }

    private function sensitiveReadRecorded(): bool
    {
        $id = $this->getKey();

        return is_int($id) && app(AuditExecution::class)->hasRead(app(AuditRegistry::class)->aliasFor($this), $id);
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
