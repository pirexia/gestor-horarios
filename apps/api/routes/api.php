<?php

use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rutas de la API (prefijo /api)
|--------------------------------------------------------------------------
|
| Denegar por defecto (INV-002): toda ruta nueva lleva su middleware de
| autorización. Las únicas rutas públicas son las de plataforma de este
| fichero; las de cada módulo viven en `app/Modules/<Modulo>/Http/routes.php`.
| Toda ruta debe aparecer en `openapi.yaml` (lo comprueba OpenApiTest).
|
*/

Route::get('/health', HealthController::class)->name('health');
