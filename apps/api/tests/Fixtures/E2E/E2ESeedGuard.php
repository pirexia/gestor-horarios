<?php

declare(strict_types=1);

namespace Tests\Fixtures\E2E;

/**
 * Guarda de `seed.php` (DEC-32): la semilla MIGRA DESDE CERO con `horarios_owner`, así que solo corre contra una base
 * de pruebas y local. Exige `APP_ENV=testing`, una base que termine en `_test` o `_e2e` y un servidor local
 * (`127.0.0.1`, `localhost`, `::1` o `postgres`, el servicio de compose). Devuelve el motivo del rechazo o null.
 */
final class E2ESeedGuard
{
    public const LOCAL_HOSTS = ['127.0.0.1', 'localhost', '::1', 'postgres'];

    /** @param  array<string, mixed>  $environment */
    public static function refusal(array $environment): ?string
    {
        $appEnv = (string) ($environment['APP_ENV'] ?? '');
        $database = (string) ($environment['DB_DATABASE'] ?? '');
        $host = (string) ($environment['DB_HOST'] ?? '');

        if ($appEnv !== 'testing') {
            return 'APP_ENV debe ser «testing» (es «'.$appEnv.'»).';
        }
        if (preg_match('/_(test|e2e)$/', $database) !== 1) {
            return 'DB_DATABASE debe terminar en «_test» o «_e2e» (es «'.$database.'»).';
        }
        if (! in_array($host, self::LOCAL_HOSTS, true)) {
            return 'DB_HOST debe ser local ('.implode(', ', self::LOCAL_HOSTS).'); es «'.$host.'».';
        }

        return null;
    }
}
