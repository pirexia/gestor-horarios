<?php

declare(strict_types=1);

namespace App\Support\Time;

use Closure;
use DateTimeZone;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Única validación en el servidor de una zona horaria IANA (DEC-62, INV-010, INV-011; REQ-CORE-070). La segunda barrera
 * es el disparador de `branches` en la base de datos.
 *
 * Fuente: `DateTimeZone::listIdentifiers()`, la lista canónica de PHP: nombres `Área/Lugar` más `UTC`. No incluye
 * desplazamientos (`+01:00`), abreviaturas (`CET`, `GMT`), `Etc/*` ni nombres antiguos (`Europe/Kiev`, `US/Eastern`).
 * La comparación es exacta, también en mayúsculas y minúsculas.
 *
 * Como toda regla no implícita, Laravel no la ejecuta con un valor vacío: quien la use añade `required`.
 */
final class IanaTimezone implements ValidationRule
{
    public static function isValid(mixed $value): bool
    {
        return is_string($value) && in_array($value, DateTimeZone::listIdentifiers(), true);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::isValid($value)) {
            $fail('timezones.invalid')->translate();
        }
    }
}
