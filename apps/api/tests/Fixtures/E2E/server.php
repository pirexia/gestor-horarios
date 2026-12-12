<?php

/*
|--------------------------------------------------------------------------
| Router del servidor embebido de PHP para el E2E real (paso 0.7, DEC-30; REQ-CORE-054)
|--------------------------------------------------------------------------
|
|   HORARIOS_E2E_ORGANIZATION_ID=<id interno> php -S 127.0.0.1:8001 -t public tests/Fixtures/E2E/server.php
|
| Hace lo mismo que el router de Laravel (estáticos de `public/` y, si no, la aplicación) y, SOLO si existe la variable,
| registra `TestingServiceProvider` justo después del registro de proveedores y fija la organización «autenticada»
| desde el estado del SERVIDOR (DEC-24): nunca una cabecera ni un parámetro del cliente (D-36). Si la variable existe y
| el entorno no es `testing` o el valor no es válido, no atiende (500) y lo registra: fallo en cerrado.
| `app/`, `bootstrap/`, `config/` y `routes/` no leen la variable ni conocen este fichero (DEC-27). Solo existe en
| `tests/`, que la imagen de producción no lleva (DEC-43).
*/

use App\Support\Audit\AuditRegistry;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Http\Request;
use Tests\Fixtures\E2E\E2EServerDecision;
use Tests\Fixtures\Http\TestingAuditActorState;
use Tests\Fixtures\Http\TestingOrganizationState;
use Tests\Fixtures\Http\TestingServiceProvider;
use Tests\Fixtures\Modules\Auditoria\Infrastructure\AuditoriaAudit;
use Tests\Support\FixtureModules;

$publicPath = getcwd();

$uri = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '');

if ($uri !== '/' && file_exists($publicPath.$uri)) {
    return false;
}

define('LARAVEL_START', microtime(true));

$root = dirname(__DIR__, 3);

require $root.'/vendor/autoload.php';

try {
    $organizationId = E2EServerDecision::organizationId(getenv());
    $actorUserId = E2EServerDecision::actorUserId(getenv());
} catch (RuntimeException $e) {
    error_log('E2E server: '.$e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json');
    echo '{"message":"Server Error"}';

    return true;
}

/** @var Application $app */
$app = require_once $root.'/bootstrap/app.php';

if ($organizationId !== null) {
    $app->afterBootstrapping(RegisterProviders::class, static function (Application $app) use ($organizationId, $actorUserId): void {
        $app->register(TestingServiceProvider::class);
        $app->make(TestingOrganizationState::class)->set($organizationId);
        // Auditoría (0.9): actor sintético y registro del *fixture* auditable, como en `Tests\TestCase`.
        $app->make(TestingAuditActorState::class)->set($actorUserId);
        AuditoriaAudit::register($app->make(AuditRegistry::class));
        // Dorado ZFIX del generador (0.10, DEC-148 c; REQ-CORE-914): solo con la variable, que exige `testing`.
        FixtureModules::register($app);
    });
}

$app->handleRequest(Request::capture());
