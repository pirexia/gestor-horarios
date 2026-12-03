<?php

declare(strict_types=1);

namespace App\Support\Queue\Failed;

use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * Saneado del texto de `failed_jobs.exception` (ADR-002 §7.6, DEC-38, REQ-CORE-043).
 *
 * Laravel guarda `(string) $exception`, que filtra datos por tres vías: (1) el mensaje de `QueryException` lleva los
 * valores ligados, (2) el mensaje del controlador de PostgreSQL incluye la línea `DETAIL` con valores de la FILA
 * (`Key (…)=(…)`, `Failing row contains (…)`), que no son valores ligados, y (3) la traza en texto lleva argumentos
 * escalares cuando `zend.exception_ignore_args` está desactivado. Aquí: se DESCARTA el mensaje de `QueryException` y
 * de `PDOException` en toda la cadena de previas (se conserva clase, SQLSTATE y el SQL con marcadores `?`), la traza se
 * compone SIN argumentos y el resultado se trunca a `$maxBytes` con corte seguro para UTF-8. Los mensajes de otras
 * excepciones se conservan (residuo aceptado, ADR-002 §10).
 */
final class ExceptionSanitizer
{
    public const TRUNCATED = "\n[truncado]";

    private const MAX_CHAIN = 10;

    public static function sanitize(Throwable $exception, int $maxBytes): string
    {
        $parts = [];
        $current = $exception;
        for ($depth = 0; $current !== null && $depth < self::MAX_CHAIN; $depth++) {
            $parts[] = self::describe($current);
            $current = $current->getPrevious();
        }

        return self::truncate(implode("\n\nCausada por: ", $parts), $maxBytes);
    }

    private static function describe(Throwable $e): string
    {
        $header = match (true) {
            $e instanceof QueryException => sprintf('%s: SQLSTATE[%s] (SQL: %s)', $e::class, self::sqlState($e->errorInfo[0] ?? $e->getCode()), $e->getSql()),
            $e instanceof PDOException => sprintf('%s: SQLSTATE[%s]', $e::class, self::sqlState($e->errorInfo[0] ?? $e->getCode())),
            default => sprintf('%s: %s', $e::class, $e->getMessage()),
        };

        return $header.sprintf(' en %s:%d', $e->getFile(), $e->getLine())."\n".self::trace($e);
    }

    private static function sqlState(mixed $value): string
    {
        return preg_match('/^[0-9A-Z]{5}$/', (string) $value) === 1 ? (string) $value : 'desconocido';
    }

    /** Traza sin argumentos: solo fichero, línea, clase y función de cada marco. */
    private static function trace(Throwable $e): string
    {
        $lines = [];
        foreach ($e->getTrace() as $i => $frame) {
            $lines[] = sprintf(
                '#%d %s%s%s%s()',
                $i,
                isset($frame['file']) ? $frame['file'].'('.($frame['line'] ?? 0).'): ' : '[función interna]: ',
                $frame['class'] ?? '',
                $frame['type'] ?? '',
                $frame['function'],
            );
        }
        $lines[] = '#'.count($lines).' {main}';

        return implode("\n", $lines);
    }

    private static function truncate(string $text, int $maxBytes): string
    {
        $maxBytes = max(0, $maxBytes);
        if (strlen($text) <= $maxBytes) {
            return $text;
        }

        // mb_strcut corta por bytes sin partir un carácter UTF-8.
        if ($maxBytes <= strlen(self::TRUNCATED)) {
            return mb_strcut($text, 0, $maxBytes, 'UTF-8');
        }

        return mb_strcut($text, 0, $maxBytes - strlen(self::TRUNCATED), 'UTF-8').self::TRUNCATED;
    }
}
