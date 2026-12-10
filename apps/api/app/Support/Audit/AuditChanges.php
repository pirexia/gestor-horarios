<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Support\Organization\OrganizationScope;
use DateTimeInterface;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Model;

/**
 * Forma de `changes` (spec 0.9 DEC-96; ADR-004 §2 y §3): `{"col": {"before", "after"}}` según la operación, y
 * `{"col": {"changed": true}}` para lo oculto. La redacción por patrón va por encima de la política y ninguna política la
 * desactiva (REQ-CORE-086).
 */
final class AuditChanges
{
    /** Nombres de columna que se tratan como secreto aunque la política diga `valor` (DEC-96). */
    public const SECRET_PATTERNS = ['*password*', '*token*', '*secret*', '*_key', '*totp*', '*recovery_code*', '*webhook_url*'];

    /** Códigos máquina admitidos como clave o valor fuera de las columnas del modelo (DEC-97). */
    public const CODE_PATTERN = '/^[a-z0-9][a-z0-9_.:-]*$/D';

    public const CODE_MAX_LENGTH = 64;

    /** Longitud máxima de un valor de columna con política `valor` en un evento explícito (tipo escalar y longitud acotados). */
    public const VALUE_MAX_LENGTH = 255;

    public static function isSecret(string $column): bool
    {
        foreach (self::SECRET_PATTERNS as $pattern) {
            if (fnmatch($pattern, strtolower($column))) {
                return true;
            }
        }

        return false;
    }

    public static function isCode(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= self::CODE_MAX_LENGTH && preg_match(self::CODE_PATTERN, $value) === 1;
    }

    /** Valor admitido en `context` según el tipo de su clave (DEC-97): `code`, `int`, `bool` o `ulid`; cualquier otro, no. */
    public static function isContextValue(?string $type, mixed $value): bool
    {
        return match ($type) {
            'code' => self::isCode($value),
            'int' => is_int($value),
            'bool' => is_bool($value),
            'ulid' => is_string($value) && preg_match(AuditExecution::REQUEST_ID_PATTERN, $value) === 1,
            default => false,
        };
    }

    /**
     * Columnas que la política no declara (DEC-93).
     *
     * @return list<string>
     */
    public static function excluded(Model $model): array
    {
        return array_values(array_filter(
            [$model->getKeyName(), OrganizationScope::COLUMN, 'public_id', $model->getCreatedAtColumn(), $model->getUpdatedAtColumn()],
            is_string(...),
        ));
    }

    /** La política efectiva de una columna: la declarada, salvo que su nombre sea de secreto. Sin declarar, lanza. */
    public static function policyOf(Model&Auditable $model, string $column): AuditValue
    {
        $declared = $model->auditValuePolicy()[$column] ?? null;
        if (! $declared instanceof AuditValue) {
            throw new InvalidAuditData("La columna «{$column}» de «{$model->getTable()}» no tiene política de auditoría.");
        }

        return self::isSecret($column) ? AuditValue::Oculto : $declared;
    }

    /**
     * Contrato de los atributos sensibles (INV-008, INV-003; REQ-CORE-084 y 091): cada uno ha de tener política declarada
     * `oculto` (nunca `valor`: el rastro no puede guardar un dato de salud) y cast `encrypted` (cifrado en reposo).
     *
     * @return list<string> incumplimientos, vacío si el modelo lo respeta
     */
    public static function sensitiveViolations(Model&Auditable $model): array
    {
        $policy = $model->auditValuePolicy();
        $violations = [];
        foreach ($model->sensitiveAttributes() as $attribute) {
            if (! ($policy[$attribute] ?? null) instanceof AuditValue) {
                $violations[] = "el atributo sensible {$attribute} no está en auditValuePolicy()";
            } elseif ($policy[$attribute] !== AuditValue::Oculto) {
                $violations[] = "el atributo sensible {$attribute} no tiene la política oculto";
            }
            $cast = $model->getCasts()[$attribute] ?? null;
            if (! is_string($cast) || ! str_starts_with($cast, 'encrypted')) {
                $violations[] = "el atributo sensible {$attribute} no tiene el cast encrypted";
            }
        }

        return $violations;
    }

    /**
     * Alta: lo que se inserta.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, array<string, mixed>>
     */
    public static function created(Model&Auditable $model, array $values): array
    {
        $changes = [];
        foreach ($values as $column => $value) {
            if (in_array($column, self::excluded($model), true)) {
                continue;
            }
            $changes[$column] = self::policyOf($model, $column) === AuditValue::Valor
                ? ['after' => self::scalar($column, $value)]
                : ['changed' => true];
        }

        return $changes;
    }

    /**
     * Modificación, borrado lógico y restauración: antes y después de cada columna que se escribe. Las excluidas de la
     * política distintas de `updated_at` (que la base de datos no deja cambiar) solo dejan constancia de que cambiaron.
     *
     * @param  array<string, mixed>  $after  columna => valor nuevo, sin `updated_at`
     * @param  array<string, mixed>  $before  columna => valor anterior de las columnas con valor
     * @return array<string, array<string, mixed>>
     */
    public static function updated(Model&Auditable $model, array $after, array $before): array
    {
        $changes = [];
        foreach ($after as $column => $value) {
            if (in_array($column, self::excluded($model), true) || self::policyOf($model, $column) !== AuditValue::Valor) {
                $changes[$column] = ['changed' => true];

                continue;
            }
            $changes[$column] = ['before' => self::scalar($column, $before[$column] ?? null), 'after' => self::scalar($column, $value)];
        }

        return $changes;
    }

    /**
     * Borrado físico: el valor anterior de todas las columnas con política `valor`.
     *
     * @param  array<string, mixed>  $before
     * @return array<string, array<string, mixed>>
     */
    public static function deleted(Model&Auditable $model, array $before): array
    {
        $changes = [];
        foreach (self::valueColumns($model) as $column) {
            $changes[$column] = ['before' => self::scalar($column, $before[$column] ?? null)];
        }

        return $changes;
    }

    /** @return list<string> columnas cuyo valor se registra */
    public static function valueColumns(Model&Auditable $model): array
    {
        return array_values(array_filter(
            array_keys($model->auditValuePolicy()),
            fn (string $column): bool => self::policyOf($model, $column) === AuditValue::Valor,
        ));
    }

    /**
     * `changes` de un evento explícito (DEC-96, REQ-CORE-090). Para una columna del modelo rige su política; cualquier
     * otra clave y sus valores solo pueden ser códigos máquina, enteros, booleanos o nulos: nunca texto libre.
     *
     * @param  array<array-key, mixed>  $changes
     * @return array<string, array<string, mixed>>
     */
    public static function explicit(?Auditable $model, array $changes): array
    {
        $policy = $model?->auditValuePolicy() ?? [];
        $result = [];
        foreach ($changes as $key => $entry) {
            if (! self::isCode($key) || ! is_array($entry) || $entry === [] || array_diff(array_keys($entry), ['before', 'after', 'changed']) !== []
                || (array_key_exists('changed', $entry) && $entry !== ['changed' => true])) {
                throw new InvalidAuditData('Forma de changes no válida (se admite before y after, o changed).');
            }

            $declared = $policy[$key] ?? null;
            if (self::isSecret($key) || $declared === AuditValue::Oculto) {
                $result[$key] = ['changed' => true];

                continue;
            }
            if ($declared === AuditValue::Valor && ! array_key_exists('changed', $entry)) {
                foreach ($entry as $value) {
                    if ($value !== null && ! is_int($value) && ! is_float($value) && ! is_bool($value)
                        && ! (is_string($value) && strlen($value) <= self::VALUE_MAX_LENGTH)) {
                        throw new InvalidAuditData("Valor de changes no admitido en «{$key}»: solo escalares, y texto de hasta ".self::VALUE_MAX_LENGTH.' caracteres.');
                    }
                }
            }
            if ($declared === null && ! array_key_exists('changed', $entry)) {
                foreach ($entry as $value) {
                    if ($value !== null && ! is_int($value) && ! is_bool($value) && ! self::isCode($value)) {
                        throw new InvalidAuditData("Valor de changes no admitido en «{$key}»: solo códigos, enteros y booleanos.");
                    }
                }
            }
            $result[$key] = $entry;
        }

        return $result;
    }

    private static function scalar(string $column, mixed $value): mixed
    {
        if ($value instanceof Expression) {
            throw new InvalidAuditData("La columna «{$column}» se escribe con una expresión: su valor no se puede auditar.");
        }

        return $value instanceof DateTimeInterface ? $value->format('Y-m-d\TH:i:s.uP') : $value;
    }
}
