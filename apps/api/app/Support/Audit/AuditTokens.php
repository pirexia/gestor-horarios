<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Closure;
use Illuminate\Database\Eloquent\Model;
use WeakMap;

/**
 * Testigos de un solo uso (ADR-004 §3): el gancho previo arma la operación prevista de una INSTANCIA y el constructor la
 * consume al escribir. Se guardan fuera del modelo (`WeakMap`: no se serializan ni se clonan y mueren con él).
 *
 * Ningún testigo sobrevive a la operación que lo armó: {@see self::around()} lo descarta al salir, también si otro oyente
 * canceló la operación. La única excepción es el de restauración, que se arma antes de `save()`; solo sirve para una
 * sentencia que ponga a nulo la columna de borrado lógico.
 */
final class AuditTokens
{
    /** @var WeakMap<Model, AuditOperation>|null */
    private static ?WeakMap $tokens = null;

    /** @var WeakMap<Model, int>|null operaciones de la instancia en curso, anidadas */
    private static ?WeakMap $depth = null;

    public static function arm(Model $model, AuditOperation $operation): void
    {
        self::tokens()[$model] = $operation;
    }

    public static function peek(Model $model): ?AuditOperation
    {
        return self::tokens()[$model] ?? null;
    }

    public static function take(Model $model): ?AuditOperation
    {
        $operation = self::peek($model);
        unset(self::tokens()[$model]);

        return $operation;
    }

    /**
     * Envuelve una operación de instancia. Al empezar descarta lo que hubiera; al terminar no deja ningún testigo. Una
     * operación anidada (un oyente que guarda la misma instancia) no consume ni destruye el de la exterior.
     *
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public static function around(Model $model, Closure $operation): mixed
    {
        self::$depth ??= new WeakMap;
        $depth = self::$depth[$model] ?? 0;
        $outer = self::peek($model);

        if ($depth > 0 || $outer !== AuditOperation::Restore) {
            unset(self::tokens()[$model]);
        }
        self::$depth[$model] = $depth + 1;

        try {
            return $operation();
        } finally {
            self::$depth[$model] = $depth;
            unset(self::tokens()[$model]);
            if ($depth > 0 && $outer !== null) {
                self::arm($model, $outer);
            }
        }
    }

    /** @return WeakMap<Model, AuditOperation> */
    private static function tokens(): WeakMap
    {
        return self::$tokens ??= new WeakMap;
    }
}
