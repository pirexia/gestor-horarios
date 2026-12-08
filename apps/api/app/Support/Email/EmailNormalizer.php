<?php

declare(strict_types=1);

namespace App\Support\Email;

use InvalidArgumentException;
use Normalizer;

/**
 * Única normalización del correo de inicio de sesión (spec 0.8 §5.4, DEC-67, D-49; REQ-AUTH-003). Quien escriba o busque
 * `users.email_normalized` pasa por aquí; la base de datos solo comprueba la forma y la unicidad.
 *
 * Recorta los espacios de los extremos (también los Unicode), aplica NFC y pasa a minúsculas la dirección completa. Sin
 * reglas de proveedor: los puntos y la `+etiqueta` se conservan. No valida que sea un correo bien formado.
 */
final class EmailNormalizer
{
    public function normalize(string $email): string
    {
        // El `(?<!\s)` evita el retroceso cuadrático con muchos espacios interiores.
        $trimmed = preg_replace('/^\s+|(?<!\s)\s+$/u', '', $email);
        if ($trimmed === null) {
            throw self::invalidEncoding();
        }

        // Segunda pasada de NFC: pasar a minúsculas puede dejar una secuencia que sí tiene forma compuesta.
        return self::nfc(mb_strtolower(self::nfc($trimmed), 'UTF-8'));
    }

    private static function nfc(string $value): string
    {
        $normalized = Normalizer::normalize($value, Normalizer::FORM_C);

        return $normalized === false ? throw self::invalidEncoding() : $normalized;
    }

    /** Sin el valor en el mensaje: un correo es un dato personal y acabaría en los registros. */
    private static function invalidEncoding(): InvalidArgumentException
    {
        return new InvalidArgumentException('El correo no es una cadena UTF-8 válida.');
    }
}
