<?php

use App\Http\Middleware\ResolveOrganization;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\Http\ProbeParentController;

/*
|--------------------------------------------------------------------------
| Rutas de prueba del aislamiento (paso 0.7; REQ-CORE-050, 051, 052 y 054)
|--------------------------------------------------------------------------
|
| Solo se cargan con APP_ENV=testing (AppServiceProvider). No están en openapi.yaml: no son API del producto.
| Patrón de la prueba de aislamiento estándar para el 1.1 (skill aislamiento-organizacion).
|
*/

Route::prefix('api/_testing')->middleware(['api', ResolveOrganization::class])->group(function (): void {
    Route::get('/probe-parents', [ProbeParentController::class, 'index']);
    Route::get('/probe-parents/{publicId}', [ProbeParentController::class, 'show']);
});
