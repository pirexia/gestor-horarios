<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;

/**
 * Comprobación de vida de la base de datos para `GET /api/health` (D-34).
 *
 * Vive en `app/Support` porque `select 1` es una consulta cruda que el test de arquitectura (T-17, REQ-CORE-055)
 * prohíbe fuera del núcleo: así la lista blanca `T17_ALLOWLIST` queda vacía (DEC-28, issue #42). No lee datos de negocio.
 */
class DatabasePing
{
    public function ping(): void
    {
        DB::select('select 1');
    }
}
