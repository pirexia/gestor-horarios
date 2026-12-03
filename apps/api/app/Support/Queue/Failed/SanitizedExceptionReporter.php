<?php

declare(strict_types=1);

namespace App\Support\Queue\Failed;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Registro de excepciones sensibles sin su mensaje (ADR-002 §7.6, REQ-CORE-043, sec M2).
 *
 * El contenido que se sanea antes de `failed_jobs` (valores ligados y línea DETAIL de `QueryException` y `PDOException`,
 * URL firmadas de clientes HTTP, destinatarios de correo) llegaría sin sanear al registro de la aplicación por el
 * `report()` normal, también desde el worker y desde `OrganizationCallQueuedHandler`. Este `reportable` lo escribe con
 * el mismo saneador y detiene el registro por defecto; el resto de excepciones sigue su camino.
 */
final class SanitizedExceptionReporter
{
    public const CATEGORY = 'exception.sanitized';

    /** @return bool|null `false` detiene el registro por defecto (ya se escribió saneado) */
    public static function report(Throwable $exception): ?bool
    {
        if (! ExceptionSanitizer::isSensitive($exception)) {
            return null;
        }

        Log::error(ExceptionSanitizer::headline($exception), [
            'event.category' => self::CATEGORY,
            'exception' => ExceptionSanitizer::sanitize($exception, (int) config('organizations.queue.failed_exception_max_bytes', 16384)),
        ]);

        return false;
    }
}
