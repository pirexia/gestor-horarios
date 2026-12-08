<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Guarda del constructor Eloquent (spec 0.9 DEC-99; ADR-004 §3 y §5; REQ-CORE-088). La comparten el constructor de
 * organización y, desde el 1.1, el del modelo raíz.
 *
 * Sobre un modelo {@see Auditable}, TODA sentencia de escritura exige y consume el testigo de la instancia que la lanza.
 * Sin él (operación masiva, silenciosa o con los eventos desactivados) lanza {@see UnauditedWrite} sin escribir. Única
 * excepción: una actualización cuya única columna es `updated_at` (*touch* y propagación de `$touches`), que no se audita.
 *
 * Los modelos no auditables conservan el comportamiento de Laravel.
 *
 * @mixin Builder<Model>
 */
trait GuardsAuditedWrites
{
    /**
     * @param  array<string, mixed>  $values
     * @return int
     */
    public function update(array $values)
    {
        $model = $this->getModel();
        if (! $model instanceof Auditable) {
            return parent::update($values);
        }

        $operation = $this->takeInstanceToken($model);
        if ($operation === null) {
            if ($this->onlyTouches(array_keys($values))) {
                return parent::update($values);
            }

            throw UnauditedWrite::statement($model->getTable(), 'update');
        }

        return app(ModelAudit::class)->update($model, $operation, $values, fn (): int => parent::update($values));
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     * @return int
     */
    public function increment($column, $amount = 1, array $extra = [])
    {
        return $this->auditedIncrement('increment', [(string) $column => true] + $extra, fn (): int => parent::increment($column, $amount, $extra));
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     * @return int
     */
    public function decrement($column, $amount = 1, array $extra = [])
    {
        return $this->auditedIncrement('decrement', [(string) $column => true] + $extra, fn (): int => parent::decrement($column, $amount, $extra));
    }

    /**
     * @param  array<string, float|int|numeric-string>  $columns
     * @param  array<string, mixed>  $extra
     * @return int
     */
    public function incrementEach(array $columns, array $extra = [])
    {
        return $this->auditedIncrement('incrementEach', $columns + $extra, fn (): int => parent::incrementEach($columns, $extra));
    }

    /**
     * @param  array<string, float|int|numeric-string>  $columns
     * @param  array<string, mixed>  $extra
     * @return int
     */
    public function decrementEach(array $columns, array $extra = [])
    {
        return $this->auditedIncrement('decrementEach', $columns + $extra, fn (): int => parent::decrementEach($columns, $extra));
    }

    /** @return mixed */
    public function delete()
    {
        $model = $this->getModel();
        if (! $model instanceof Auditable) {
            return parent::delete();
        }
        $this->requireDeleteToken($model, 'delete');

        return app(ModelAudit::class)->delete($model, fn (): mixed => parent::delete());
    }

    /** @return mixed */
    public function forceDelete()
    {
        $model = $this->getModel();
        if (! $model instanceof Auditable) {
            return $this->performForceDelete();
        }
        $this->requireDeleteToken($model, 'forceDelete');

        return app(ModelAudit::class)->delete($model, fn (): mixed => $this->performForceDelete());
    }

    /**
     * @param  string|array<int, string>|null  $column
     * @return int|false
     */
    public function touch($column = null)
    {
        $model = $this->getModel();
        if ($model instanceof Auditable && $column !== null && ! $this->onlyTouches((array) $column)) {
            throw UnauditedWrite::statement($model->getTable(), 'touch');
        }

        return parent::touch($column);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<int, string>|string  $uniqueBy
     * @param  array<array-key, mixed>|null  $update
     * @return int
     */
    public function upsert(array $values, $uniqueBy, $update = null)
    {
        $this->rejectIfAuditable('upsert');

        return parent::upsert($values, $uniqueBy, $update);
    }

    /*
     * Los siguientes no los define el constructor Eloquent: los resolvería `__call` contra el query builder base. Al
     * declararlos aquí tienen prioridad; para un modelo no auditable se delega en `__call`, como siempre.
     */

    /** @param  array<array-key, mixed>  $values */
    public function insert(array $values): mixed
    {
        $model = $this->getModel();
        if (! $model instanceof Auditable) {
            return parent::__call('insert', [$values]);
        }
        $this->requireInsertToken($model, 'insert', $values);

        return app(ModelAudit::class)->insert($model, $values, fn (): mixed => parent::__call('insert', [$values]));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  string|null  $sequence
     */
    public function insertGetId(array $values, $sequence = null): mixed
    {
        $model = $this->getModel();
        if (! $model instanceof Auditable) {
            return parent::__call('insertGetId', [$values, $sequence]);
        }
        $this->requireInsertToken($model, 'insertGetId', $values);

        return app(ModelAudit::class)->insert($model, $values, fn (): mixed => parent::__call('insertGetId', [$values, $sequence]));
    }

    /** @param  array<array-key, mixed>  $values */
    public function insertOrIgnore(array $values): mixed
    {
        $this->rejectIfAuditable('insertOrIgnore');

        return parent::__call('insertOrIgnore', [$values]);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<int, string>  $returning
     * @param  array<int, string>|string|null  $uniqueBy
     */
    public function insertOrIgnoreReturning(array $values, array $returning = ['*'], array|string|null $uniqueBy = null): mixed
    {
        $this->rejectIfAuditable('insertOrIgnoreReturning');

        return parent::__call('insertOrIgnoreReturning', [$values, $returning, $uniqueBy]);
    }

    /** @param  array<int, string>  $columns */
    public function insertUsing(array $columns, mixed $query): mixed
    {
        $this->rejectIfAuditable('insertUsing');

        return parent::__call('insertUsing', [$columns, $query]);
    }

    /** @param  array<int, string>  $columns */
    public function insertOrIgnoreUsing(array $columns, mixed $query): mixed
    {
        $this->rejectIfAuditable('insertOrIgnoreUsing');

        return parent::__call('insertOrIgnoreUsing', [$columns, $query]);
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     * @param  array<array-key, mixed>|callable  $values
     */
    public function updateOrInsert(array $attributes, array|callable $values = []): mixed
    {
        $this->rejectIfAuditable('updateOrInsert');

        return parent::__call('updateOrInsert', [$attributes, $values]);
    }

    /** @param  array<array-key, mixed>  $values */
    public function updateFrom(array $values): mixed
    {
        $this->rejectIfAuditable('updateFrom');

        return parent::__call('updateFrom', [$values]);
    }

    public function truncate(): mixed
    {
        $this->rejectIfAuditable('truncate');

        return parent::__call('truncate', []);
    }

    /** El borrado físico del constructor, sin la guarda. */
    protected function performForceDelete(): mixed
    {
        return parent::forceDelete();
    }

    private function rejectIfAuditable(string $method): void
    {
        if ($this->getModel() instanceof Auditable) {
            throw UnauditedWrite::statement($this->getModel()->getTable(), $method);
        }
    }

    /**
     * El testigo solo vale para la sentencia de SU instancia: la que filtra únicamente por su clave
     * (`setKeysForSaveQuery`). Una consulta más amplia lanzada desde el mismo modelo no lo consume.
     */
    private function takeInstanceToken(Model $model): ?AuditOperation
    {
        $wheres = $this->getQuery()->wheres;
        if (! $model->exists || count($wheres) !== 1) {
            return null;
        }

        $where = $wheres[0];
        $key = $model->getRawOriginal($model->getKeyName()) ?? $model->getKey();
        if (($where['type'] ?? null) !== 'Basic' || ($where['operator'] ?? null) !== '='
            || ! in_array($where['column'] ?? null, [$model->getKeyName(), $model->getQualifiedKeyName()], true)
            || $key === null || ($where['value'] ?? null) !== $key) {
            return null;
        }

        return AuditTokens::take($model);
    }

    private function requireDeleteToken(Model $model, string $method): void
    {
        if ($this->takeInstanceToken($model) !== AuditOperation::Delete) {
            throw UnauditedWrite::statement($model->getTable(), $method);
        }
    }

    /** @param  array<array-key, mixed>  $values  una sola fila, asociativa */
    private function requireInsertToken(Model $model, string $method, array $values): void
    {
        if ($model->exists || $values === [] || array_is_list($values) || $this->getQuery()->wheres !== []
            || AuditTokens::take($model) !== AuditOperation::Create) {
            throw UnauditedWrite::statement($model->getTable(), $method);
        }
    }

    /**
     * @param  array<string, mixed>  $columns
     * @param  \Closure(): int  $statement
     */
    private function auditedIncrement(string $method, array $columns, \Closure $statement): int
    {
        $model = $this->getModel();
        if (! $model instanceof Auditable) {
            return $statement();
        }
        if ($this->takeInstanceToken($model) !== AuditOperation::Update) {
            throw UnauditedWrite::statement($model->getTable(), $method);
        }

        return app(ModelAudit::class)->increment($model, $columns, $statement);
    }

    /** @param  array<int, mixed>  $columns */
    private function onlyTouches(array $columns): bool
    {
        $updatedAt = $this->getModel()->getUpdatedAtColumn();
        if (! $this->getModel()->usesTimestamps() || $updatedAt === null || $columns === []) {
            return false;
        }

        return array_diff($columns, [$updatedAt, $this->getModel()->qualifyColumn($updatedAt)]) === [];
    }
}
