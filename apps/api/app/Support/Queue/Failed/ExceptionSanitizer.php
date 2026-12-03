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

    /**
     * Excepciones de clientes externos (HTTP, correo) cuyo mensaje suele llevar URLs con firma, tokens o destinatarios:
     * como las de base de datos, solo se conserva la clase (sec M1).
     */
    private const MESSAGELESS_NAMESPACES = ['GuzzleHttp\\Exception\\', 'Illuminate\\Http\\Client\\', 'Symfony\\Component\\Mailer\\Exception\\'];

    public static function sanitize(Throwable $exception, int $maxBytes): string
    {
        $parts = [];
        $current = $exception;
        for ($depth = 0; $current !== null && $depth < self::MAX_CHAIN; $depth++) {
            $parts[] = self::describe($current);
            $current = $current->getPrevious();
        }

        // Se normaliza ANTES de truncar: UTF-8 inválido o un byte NUL harían fallar el INSERT en PostgreSQL (db H3).
        $text = str_replace("\0", '', mb_scrub(implode("\n\nCausada por: ", $parts), 'UTF-8'));

        return self::truncate($text, $maxBytes);
    }

    /**
     * ¿Algún eslabón de la cadena es una excepción cuyo mensaje puede llevar valores o secretos (base de datos, cliente
     * HTTP o de correo)? Esas son las que no deben llegar al registro con su mensaje (sec M2).
     */
    public static function isSensitive(Throwable $exception): bool
    {
        for ($e = $exception, $i = 0; $e !== null && $i < self::MAX_CHAIN; $e = $e->getPrevious(), $i++) {
            if ($e instanceof PDOException || self::isMessageless($e)) {
                return true;
            }
        }

        return false;
    }

    /** Primera línea saneada (sin traza): el mensaje que debe llegar a los registros en lugar del de la excepción (sec M2). */
    public static function headline(Throwable $exception): string
    {
        return str_replace("\0", '', mb_scrub(self::header($exception), 'UTF-8'));
    }

    private static function describe(Throwable $e): string
    {
        return self::header($e).sprintf(' en %s:%d', $e->getFile(), $e->getLine())."\n".self::trace($e);
    }

    private static function header(Throwable $e): string
    {
        return match (true) {
            $e instanceof QueryException => sprintf('%s: SQLSTATE[%s] (SQL: %s)', $e::class, self::sqlState($e->errorInfo[0] ?? $e->getCode()), $e->getSql()),
            $e instanceof PDOException => sprintf('%s: SQLSTATE[%s]', $e::class, self::sqlState($e->errorInfo[0] ?? $e->getCode())),
            self::isMessageless($e) => $e::class,
            // Cualquier otro mensaje se conserva (residuo aceptado, ADR-002 §10) salvo las URL, que pueden llevar firmas o tokens.
            default => sprintf('%s: %s', $e::class, preg_replace('#https?://\S+#i', '[url]', $e->getMessage())),
        };
    }

    private static function isMessageless(Throwable $e): bool
    {
        foreach (self::MESSAGELESS_NAMESPACES as $namespace) {
            if (str_starts_with($e::class, $namespace)) {
                return true;
            }
        }

        return false;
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
