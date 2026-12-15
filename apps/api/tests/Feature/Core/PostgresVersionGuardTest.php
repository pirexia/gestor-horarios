<?php

use App\Support\Database\DeploymentGuardFailed;
use App\Support\Database\PostgresServerVersion;
use App\Support\Database\PostgresVersionGuard;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\NoPendingMigrations;

// Paso 0.12 · REQ-CORE-933 (T; D-43, OPEN-12-12 A) · Versión mínima de PostgreSQL en despliegue: 19.1 en producción, 19.0 en staging.
// La versión se inyecta (`PostgresServerVersion`); la suite corre contra el PostgreSQL de pruebas, que no se toca.

/** Sustituye el servicio de versión por uno fijo; `$asked` recoge la conexión por la que se le preguntó cada vez. */
function fakePostgresVersion(int $number, ?ArrayObject &$asked = null): void
{
    $asked = new ArrayObject;
    app()->instance(PostgresServerVersion::class, new class($number, $asked) extends PostgresServerVersion
    {
        public function __construct(private readonly int $number, private readonly ArrayObject $asked) {}

        public function number(?string $connection = null): int
        {
            $this->asked->append($connection);

            return $this->number;
        }
    });
}

it('REQ-CORE-933 · producción falla por debajo de 19.1 y admite 19.1 y posteriores', function (int $version, bool $fails) {
    $thrown = null;
    try {
        PostgresVersionGuard::assertFor('production', $version, fn () => null);
    } catch (DeploymentGuardFailed $e) {
        $thrown = $e;
    }

    expect($thrown !== null)->toBe($fails);
    if ($fails) {
        expect($thrown->conditions)->toBe(['postgres.version']);
    }
})->with([
    '19.0' => [190000, true],
    '18.5' => [180005, true],
    '17.2' => [170002, true],
    'sin versión' => [0, true],
    '19.1' => [190001, false],
    '19.2' => [190002, false],
    '20.0' => [200000, false],
]);

it('REQ-CORE-933 · staging admite la 19.0 y falla por debajo', function (int $version, bool $fails) {
    $call = fn () => PostgresVersionGuard::assertFor('staging', $version, fn () => null);

    $fails ? expect($call)->toThrow(DeploymentGuardFailed::class) : expect($call)->not->toThrow(DeploymentGuardFailed::class);
})->with([[190000, false], [190001, false], [180005, true]]);

it('REQ-CORE-933 · M-2: solo staging admite la 19.0; cualquier otro entorno no exento (production, prod, Production, live, vacío) exige la 19.1', function (string $environment) {
    expect(fn () => PostgresVersionGuard::assertFor($environment, 190000, fn () => null))->toThrow(DeploymentGuardFailed::class)
        ->and(fn () => PostgresVersionGuard::assertFor($environment, 190001, fn () => null))->not->toThrow(DeploymentGuardFailed::class);
})->with(['production', 'prod', 'Production', 'PRODUCTION', 'live', 'Staging', 'preprod', '']);

it('REQ-CORE-933 · con local y testing no actúa, sea cual sea la versión', function (string $environment) {
    expect(fn () => PostgresVersionGuard::assertFor($environment, 160000, fn () => null))->not->toThrow(DeploymentGuardFailed::class);
})->with(['local', 'testing']);

it('REQ-CORE-933 · lo registra con el entorno y las versiones mínima y encontrada, nada más', function () {
    $lines = [];
    try {
        PostgresVersionGuard::assertFor('production', 190000, function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
    } catch (DeploymentGuardFailed) {
        // esperado: lo que se comprueba es el evento registrado
    }

    expect($lines)->toHaveCount(1)
        ->and(json_decode($lines[0], true))->toBe([
            'event' => 'deployment.postgres_version_too_low', 'environment' => 'production', 'minimum' => 190001, 'found' => 190000,
        ]);
});

it('REQ-CORE-933 · al migrar en producción con un servidor inferior a 19.1 el evento de migraciones falla antes de migrar (también si no hay nada pendiente)', function () {
    app()->detectEnvironment(fn () => 'production');
    fakePostgresVersion(190000, $asked);

    expect(fn () => event(new MigrationsStarted('up', [])))->toThrow(DeploymentGuardFailed::class)
        ->and(fn () => event(new NoPendingMigrations('up')))->toThrow(DeploymentGuardFailed::class)
        ->and(fn () => event(new MigrationsStarted('down', [])))->toThrow(DeploymentGuardFailed::class);
});

it('REQ-CORE-933 · con 19.1 en producción, y con 19.0 en staging, migrar sigue adelante', function () {
    app()->detectEnvironment(fn () => 'production');
    fakePostgresVersion(190001);
    expect(fn () => event(new MigrationsStarted('up', [])))->not->toThrow(DeploymentGuardFailed::class);

    app()->detectEnvironment(fn () => 'staging');
    fakePostgresVersion(190000);
    expect(fn () => event(new MigrationsStarted('up', [])))->not->toThrow(DeploymentGuardFailed::class);
});

it('REQ-CORE-933 · la versión se pregunta a la conexión de la orden de migraciones', function () {
    app()->detectEnvironment(fn () => 'production');
    fakePostgresVersion(190001, $asked);

    event(new MigrationsStarted('up', ['database' => 'pgsql_owner']));
    event(new NoPendingMigrations('up'));

    expect($asked->getArrayCopy())->toBe(['pgsql_owner', null]);
});

it('REQ-CORE-933 · en testing (la suite) el evento de migraciones no consulta la versión', function () {
    fakePostgresVersion(100000, $asked);

    event(new MigrationsStarted('up', []));

    expect($asked->getArrayCopy())->toBe([]);
});

it('REQ-CORE-933 · el servicio real lee server_version_num del servidor y devuelve un entero plausible', function () {
    expect(app(PostgresServerVersion::class)->number())->toBeInt()->toBeGreaterThanOrEqual(140000);
});
