<?php

declare(strict_types=1);

namespace Tests\Fixtures\E2E;

use RuntimeException;

/**
 * Decide si un proceso de API del E2E real registra el resolutor y las rutas de prueba (DEC-30, REQ-CORE-050).
 *
 * Sin `HORARIOS_E2E_ORGANIZATION_ID` no registra nada: la aplicación es la misma que en producción. Con la variable
 * exige `APP_ENV=testing` y un entero positivo (el ID INTERNO de la organización, DEC-32); si no, falla en cerrado.
 * El valor lo fija el operador del proceso, jamás la petición (D-36).
 *
 * `HORARIOS_E2E_ACTOR_USER_ID`, opcional y con las mismas reglas, dice qué usuario sintético actúa (paso 0.9, spec §11.3).
 */
final class E2EServerDecision
{
    public const VARIABLE = 'HORARIOS_E2E_ORGANIZATION_ID';

    public const ACTOR_VARIABLE = 'HORARIOS_E2E_ACTOR_USER_ID';

    /**
     * @param  array<string, mixed>  $environment  variables del proceso (normalmente `getenv()`)
     * @return int|null ID interno de la organización a registrar, o null si no se registra nada
     *
     * @throws RuntimeException entorno distinto de `testing` o valor inválido
     */
    public static function organizationId(array $environment): ?int
    {
        return self::positiveInteger($environment, self::VARIABLE, 'ID interno de la organización');
    }

    /**
     * @param  array<string, mixed>  $environment
     * @return int|null usuario sintético que actúa, o null si las peticiones van sin usuario
     *
     * @throws RuntimeException entorno distinto de `testing` o valor inválido
     */
    public static function actorUserId(array $environment): ?int
    {
        return self::positiveInteger($environment, self::ACTOR_VARIABLE, 'ID interno del usuario');
    }

    /** @param  array<string, mixed>  $environment */
    private static function positiveInteger(array $environment, string $variable, string $meaning): ?int
    {
        $raw = $environment[$variable] ?? null;

        if ($raw === null || $raw === false) {
            return null;
        }

        if (($environment['APP_ENV'] ?? null) !== 'testing') {
            throw new RuntimeException($variable.' solo se admite con APP_ENV=testing.');
        }

        if (! is_string($raw) || preg_match('/^[1-9][0-9]*$/', $raw) !== 1 || strlen($raw) > 18) {
            throw new RuntimeException($variable.' debe ser un entero positivo ('.$meaning.').');
        }

        return (int) $raw;
    }
}
