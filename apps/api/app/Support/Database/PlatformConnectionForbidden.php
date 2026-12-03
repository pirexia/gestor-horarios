<?php

declare(strict_types=1);

namespace App\Support\Database;

use RuntimeException;

/**
 * Se intentó resolver la conexión `pgsql_platform` (BYPASSRLS) mientras se atiende una petición HTTP (REQ-CORE-032) o
 * se ejecuta un trabajo de organización en el worker (REQ-CORE-056).
 */
final class PlatformConnectionForbidden extends RuntimeException
{
    public static function duringHttpRequest(): self
    {
        return new self('La conexión de plataforma (BYPASSRLS) no puede usarse mientras se atiende una petición HTTP.');
    }

    public static function duringOrganizationJob(): self
    {
        return new self('La conexión de plataforma (BYPASSRLS) no puede usarse dentro de un trabajo de organización.');
    }
}
