<?php

declare(strict_types=1);

namespace App\Support\Health;

use Illuminate\Support\Facades\Redis;

/**
 * Comprobación de vida de Redis para `GET /api/health` (D-34).
 *
 * Vive en `app/Support` porque la fachada `Redis::` queda prohibida fuera del núcleo (T-17, REQ-CORE-055): un acceso
 * directo a Redis se salta el prefijo de organización de la caché. Un `PING` no lee ni escribe ninguna clave.
 */
class RedisPing
{
    public function ping(): void
    {
        Redis::connection()->ping();
    }
}
