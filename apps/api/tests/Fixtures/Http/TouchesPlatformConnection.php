<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Middleware global de prueba: intenta usar la conexión de plataforma ANTES del enrutador (REQ-CORE-032). */
final class TouchesPlatformConnection
{
    public function handle(Request $request, Closure $next): Response
    {
        DB::connection('pgsql_platform')->select('select 1');

        return $next($request);
    }
}
