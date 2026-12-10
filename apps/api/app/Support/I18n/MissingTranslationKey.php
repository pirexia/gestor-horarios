<?php

declare(strict_types=1);

namespace App\Support\I18n;

use RuntimeException;

/** Clave de idioma inexistente en `local` y `testing` (DEC-105, REQ-CORE-097). Mensaje técnico, no visible. */
final class MissingTranslationKey extends RuntimeException
{
    public static function for(string $key, string $locale): self
    {
        return new self("Clave de idioma inexistente: «{$key}» ({$locale}).");
    }
}
