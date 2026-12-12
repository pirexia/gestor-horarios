<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rutas del módulo ZFIX (generado por `make:module`, stubs v1; spec 0.10)
|--------------------------------------------------------------------------
|
| Sin rutas todavía (DEC-131). Toda ruta lleva `->middleware('permission:zfix.<recurso>.<accion>')` (INV-002,
| REQ-CORE-907). Si el módulo no es esencial, el grupo lleva `module-enabled:ZFIX` antes de `permission:`. Cada ruta
| nueva debe aparecer en `openapi.yaml`.
|
*/

Route::prefix('api')
    ->middleware(['api', 'organization', 'module-enabled:ZFIX'])
    ->group(function (): void {
        //
    });
