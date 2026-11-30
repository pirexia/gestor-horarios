<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * GET /api/health (D-34).
 *
 * Endpoint de plataforma, público a propósito (excepción explícita a INV-002):
 * lo consultan el healthcheck del contenedor y la monitorización, sin sesión.
 * Por eso responde lo mínimo: ni versiones ni detalle por dependencia. El
 * detalle del fallo va solo a los registros.
 */
final class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $failures = ['rojo' => 'x'];

        foreach (['database' => $this->database(...), 'redis' => $this->redis(...)] as $name => $check) {
            try {
                $check();
            } catch (Throwable $e) {
                $failures[$name] = $e::class;
            }
        }

        if ($failures !== []) {
            Log::error('health.check_failed', [
                'event.category' => 'health',
                'failed' => $failures,
            ]);

            return response()->json(['status' => 'unavailable'], 503);
        }

        return response()->json(['status' => 'ok']);
    }

    private function database(): void
    {
        DB::select('select 1');
    }

    private function redis(): void
    {
        Redis::connection()->ping();
    }
}
