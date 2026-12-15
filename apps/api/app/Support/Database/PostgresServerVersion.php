<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;

/**
 * Versión del servidor PostgreSQL de una conexión, en el formato numérico de `server_version_num` (190001 = 19.1).
 * Es un servicio del contenedor para que los tests inyecten una versión (REQ-CORE-933); vive en `app/Support` porque
 * `show` es una consulta cruda que T-17 prohíbe fuera del núcleo. No lee datos de negocio.
 */
class PostgresServerVersion
{
    public function number(?string $connection = null): int
    {
        $row = DB::connection($connection)->selectOne('show server_version_num');

        return (int) ($row->server_version_num ?? 0);
    }
}
