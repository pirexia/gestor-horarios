<?php

/*
|--------------------------------------------------------------------------
| Semilla del E2E real (paso 0.7, DEC-32; REQ-CORE-054 · paso 0.8, DEC-74; REQ-CORE-082)
|--------------------------------------------------------------------------
|
|   E2E_MANIFEST=/ruta/manifiesto.json php tests/Fixtures/E2E/seed.php
|
| Es el ÚNICO paso del E2E con credenciales de `horarios_owner` y `horarios_platform` (DB_OWNER_*, DB_PLATFORM_*): los
| procesos de API solo reciben las de `horarios_app`. Se niega a correr si APP_ENV no es `testing`, si la base no
| termina en `_test` o `_e2e` o si DB_HOST no es local (E2ESeedGuard: protege la base de desarrollo y las ajenas). Migra DESDE CERO con `pgsql_owner` las migraciones del
| producto, las de `tests/Fixtures/Database/migrations` y la del dorado ZFIX (0.10, REQ-CORE-914), siembra «Organización Ficticia A» y «B» con `ProbeData` y
| escribe el manifiesto (public_id, códigos, centinelas sintéticos e ID internos). Nunca datos reales.
|
| Además (0.8) crea A y B en la tabla REAL `organizations`, con los mismos ID internos, y sus `branches`: con
| `pgsql_owner`, porque en el 0.8 ningún rol de la aplicación da de alta organizaciones (DEC-59).
|
| Auditoría (0.9, spec §11.3): un elemento del *fixture* auditable por organización, con un centinela sensible
| sintético, y el usuario sintético que actuará en cada API.
*/

use App\Support\Audit\AuditRegistry;
use App\Support\Organization\OrganizationContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Tests\Fixtures\E2E\E2ESeedGuard;
use Tests\Fixtures\Modules\Auditoria\Infrastructure\AuditoriaAudit;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;
use Tests\Support\CoreData;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;

$root = dirname(__DIR__, 3);

require $root.'/vendor/autoload.php';

$fail = static function (string $message): never {
    fwrite(STDERR, 'seed.php: '.$message.PHP_EOL);
    exit(1);
};

$manifestPath = getenv('E2E_MANIFEST') ?: '';

$refusal = E2ESeedGuard::refusal(getenv());
if ($refusal !== null) {
    $fail('se niega a correr: '.$refusal);
}
if ($manifestPath === '') {
    $fail('falta E2E_MANIFEST (ruta del manifiesto JSON).');
}
$database = getenv('DB_DATABASE');

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$status = Artisan::call('migrate:fresh', [
    '--database' => 'pgsql_owner',
    '--path' => [$root.'/database/migrations', $root.'/tests/Fixtures/Database/migrations', $root.'/tests/Fixtures/Modules/Zfix/Database/migrations'],
    '--realpath' => true,
    '--force' => true,
]);
if ($status !== 0) {
    $fail('migrate:fresh falló: '.Artisan::output());
}

// La conexión de migración no debe quedar abierta para el resto del proceso.
$app->make('db')->purge('pgsql_owner');

ProbeData::seedWithModels();

// Tablas reales: mismos códigos y mismo número de branches en A y en B; el centinela de cada una va en el nombre.
OrganizationData::createPair();
$branches = [];
foreach (['A' => [OrganizationData::ORG_A, ProbeData::SENTINEL_A], 'B' => [OrganizationData::ORG_B, ProbeData::SENTINEL_B]] as $key => [$id, $sentinel]) {
    foreach (['FIC-01', 'FIC-02'] as $code) {
        $row = CoreData::branch(['code' => $code, 'name' => $sentinel]);
        CoreData::seed('branches', $id, $row);
        $branches[$key][] = ['publicId' => $row['public_id'], 'code' => $code];
    }
}
$app->make('db')->purge('pgsql_owner');

AuditoriaAudit::register($app->make(AuditRegistry::class));
$audit = [];
foreach (['A' => [OrganizationData::ORG_A, 9101], 'B' => [OrganizationData::ORG_B, 9202]] as $key => [$id, $actorUserId]) {
    $sensitive = 'CENTINELA-SINTETICO-SENSIBLE-'.$key;
    $item = $app->make(OrganizationContext::class)->runFor($id, static fn () => AuditItem::query()->create([
        'name' => 'Elemento de auditoría', 'sensitive_note' => $sensitive,
    ]));
    $audit[$key] = ['actorUserId' => $actorUserId, 'auditItem' => ['publicId' => $item->public_id, 'sensitive' => $sensitive]];
}

$manifest = ['organizations' => []];
foreach (['A' => [ProbeData::ORG_A, ProbeData::SENTINEL_A], 'B' => [ProbeData::ORG_B, ProbeData::SENTINEL_B]] as $key => [$id, $sentinel]) {
    $parents = [];
    foreach (ProbeData::CODES as $index => $code) {
        $parents[] = ['publicId' => ProbeData::parentPublicId($id, $index), 'code' => $code];
    }
    $manifest['organizations'][$key] = [
        'internalId' => $id,
        'publicId' => ProbeData::organizationPublicId($id),
        'sentinel' => $sentinel,
        'parents' => $parents,
        'branches' => $branches[$key],
    ] + $audit[$key];
}

if (file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) === false) {
    $fail('no se pudo escribir el manifiesto en '.$manifestPath.'.');
}

fwrite(STDOUT, 'seed.php: base «'.$database.'» migrada y sembrada; manifiesto en '.$manifestPath.PHP_EOL);
