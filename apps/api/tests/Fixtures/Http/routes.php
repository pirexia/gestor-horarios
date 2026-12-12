<?php

use App\Http\Middleware\ResolveOrganization;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\Http\ProbeAuditController;
use Tests\Fixtures\Http\ProbeBranchController;
use Tests\Fixtures\Http\ProbeParentController;
use Tests\Fixtures\Http\ProbeZfixController;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;

/*
|--------------------------------------------------------------------------
| Rutas de prueba del aislamiento (paso 0.7; REQ-CORE-050, 051, 052 y 054)
|--------------------------------------------------------------------------
|
| Las carga `TestingServiceProvider` (DEC-43: viven en tests/, no en routes/). Lo registran `Tests\TestCase` y, en el E2E real,
| el router de `tests/Fixtures/E2E/server.php` (DEC-30), solo con APP_ENV=testing. No están en openapi.yaml: no son API del producto.
| Patrón de la prueba de aislamiento estándar para el 1.1 (skill aislamiento-organizacion).
|
*/

Route::prefix('api/_testing')->middleware(['api', ResolveOrganization::class])->group(function (): void {
    Route::get('/probe-parents', [ProbeParentController::class, 'index']);
    Route::get('/probe-parents/{publicId}', [ProbeParentController::class, 'show']);
    // Tabla REAL del núcleo (paso 0.8, DEC-74; REQ-CORE-082).
    Route::get('/branches', [ProbeBranchController::class, 'index']);
    Route::get('/branches/{publicId}', [ProbeBranchController::class, 'show']);
    // Auditoría sobre el *fixture* auditable (paso 0.9, spec §11.3).
    Route::post('/audit/items', [ProbeAuditController::class, 'store']);
    Route::patch('/audit/items/{publicId}', [ProbeAuditController::class, 'update']);
    Route::get('/audit/items/{publicId}', [ProbeAuditController::class, 'show']);
    Route::get('/audit/items/{publicId}/sensitive', [ProbeAuditController::class, 'sensitive']);
    Route::get('/audit/items/{publicId}/unrecorded', [ProbeAuditController::class, 'unrecorded']);
    // Sondas de la red de seguridad del «no encontrado» (issue #99): fixtures, no ejemplo a seguir.
    Route::get('/audit/items/{publicId}/or-fail', [ProbeAuditController::class, 'orFail']);
    Route::get('/audit/bound/{item}', fn (AuditItem $item) => response()->json(['data' => ['public_id' => $item->public_id]]));   // debe fallar en cerrado
    Route::get('/audit/items/{publicId}/trail', [ProbeAuditController::class, 'trail']);
    // Dorado ZFIX del generador (paso 0.10, DEC-145 y DEC-147; REQ-CORE-914).
    Route::post('/zfix/things', [ProbeZfixController::class, 'store']);
    Route::get('/zfix/things', [ProbeZfixController::class, 'index']);
    Route::get('/zfix/raw-count', [ProbeZfixController::class, 'rawCount']);
    Route::get('/zfix/audit-count', [ProbeZfixController::class, 'auditCount']);
    Route::get('/zfix/things/{publicId}', [ProbeZfixController::class, 'show']);
});

// Comprobación de que el proceso tiene APP_KEY y cifra (E2E con apps/api/.env oculto): sin organización, solo `api`.
Route::prefix('api/_testing')->middleware(['api'])->get('/crypt-probe', fn () => response()->json(['ok' => decrypt(encrypt('e2e')) === 'e2e']));
