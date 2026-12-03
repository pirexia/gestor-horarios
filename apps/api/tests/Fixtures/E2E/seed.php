<?php

/*
|--------------------------------------------------------------------------
| Semilla del E2E real (paso 0.7, DEC-32; REQ-CORE-054)
|--------------------------------------------------------------------------
|
|   E2E_MANIFEST=/ruta/manifiesto.json php tests/Fixtures/E2E/seed.php
|
| Es el ÚNICO paso del E2E con credenciales de `horarios_owner` y `horarios_platform` (DB_OWNER_*, DB_PLATFORM_*): los
| procesos de API solo reciben las de `horarios_app`. Se niega a correr si APP_ENV no es `testing` o si la base no
| termina en `_test` o `_e2e` (protege la base de desarrollo). Migra DESDE CERO con `pgsql_owner` las migraciones del
| producto y las de `tests/Fixtures/Database/migrations`, siembra «Organización Ficticia A» y «B» con `ProbeData` y
| escribe el manifiesto (public_id, códigos, centinelas sintéticos e ID internos). Nunca datos reales.
*/

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\ProbeData;

$root = dirname(__DIR__, 3);

require $root.'/vendor/autoload.php';

$fail = static function (string $message): never {
    fwrite(STDERR, 'seed.php: '.$message.PHP_EOL);
    exit(1);
};

$environment = getenv('APP_ENV') ?: '';
$database = getenv('DB_DATABASE') ?: '';
$manifestPath = getenv('E2E_MANIFEST') ?: '';

if ($environment !== 'testing') {
    $fail('se niega a correr: APP_ENV debe ser «testing» (es «'.$environment.'»).');
}
if (preg_match('/_(test|e2e)$/', $database) !== 1) {
    $fail('se niega a correr: DB_DATABASE debe terminar en «_test» o «_e2e» (es «'.$database.'»).');
}
if ($manifestPath === '') {
    $fail('falta E2E_MANIFEST (ruta del manifiesto JSON).');
}

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$status = Artisan::call('migrate:fresh', [
    '--database' => 'pgsql_owner',
    '--path' => [$root.'/database/migrations', $root.'/tests/Fixtures/Database/migrations'],
    '--realpath' => true,
    '--force' => true,
]);
if ($status !== 0) {
    $fail('migrate:fresh falló: '.Artisan::output());
}

// La conexión de migración no debe quedar abierta para el resto del proceso.
$app->make('db')->purge('pgsql_owner');

ProbeData::seedWithModels();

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
    ];
}

if (file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) === false) {
    $fail('no se pudo escribir el manifiesto en '.$manifestPath.'.');
}

fwrite(STDOUT, 'seed.php: base «'.$database.'» migrada y sembrada; manifiesto en '.$manifestPath.PHP_EOL);
