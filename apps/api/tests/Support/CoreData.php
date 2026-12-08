<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Filas sintéticas de las tablas reales del núcleo (`branches`, `people`, `users`, `user_identities`; paso 0.8). Nunca datos reales. */
final class CoreData
{
    private static int $sequence = 0;

    /** ULID en minúsculas (DEC-54), distinto en cada llamada. */
    public static function publicId(): string
    {
        return '01m'.str_pad((string) ++self::$sequence, 23, '0', STR_PAD_LEFT);
    }

    /** @param  array<string, mixed>  $overrides */
    public static function branch(array $overrides = []): array
    {
        return $overrides + [
            'public_id' => self::publicId(), 'code' => 'FIC-A-01', 'name' => 'Sede Ficticia', 'country_code' => 'ES',
            'region_code' => 'ES-MD', 'municipality_code' => 'municipio-ficticio', 'timezone' => 'Europe/Madrid',
        ];
    }

    /** @param  array<string, mixed>  $overrides */
    public static function person(array $overrides = []): array
    {
        return $overrides + ['public_id' => self::publicId(), 'given_name' => 'Persona', 'family_name' => 'Ficticia'];
    }

    /** @param  array<string, mixed>  $overrides */
    public static function user(int $personId, array $overrides = []): array
    {
        return $overrides + [
            'public_id' => self::publicId(), 'person_id' => $personId,
            'email' => 'persona.a1@example.com', 'email_normalized' => 'persona.a1@example.com',
        ];
    }

    /** Identidad `entra` con `tid` y `oid` sintéticos.  @param  array<string, mixed>  $overrides */
    public static function identity(int $userId, array $overrides = []): array
    {
        return $overrides + [
            'public_id' => self::publicId(), 'user_id' => $userId, 'provider' => 'entra',
            'entra_tenant_id' => '00000000-0000-4000-8000-00000000000a',
            'entra_object_id' => '00000000-0000-4000-8000-0000000000a1',
            'linked_at' => '2026-12-08 10:00:00+00',
        ];
    }

    /**
     * Siembra una fila CONFIRMADA como `horarios_owner` (se borra con {@see OrganizationData::purge()}): no deja en la
     * transacción del test el bloqueo consultivo que impediría después cambiar el estado de la organización.
     *
     * @param  array<string, mixed>  $row
     * @return int el `id` de la fila sembrada
     */
    public static function seed(string $table, int $organizationId, array $row): int
    {
        $owner = DB::connection('pgsql_owner');

        return $owner->transaction(static function () use ($owner, $table, $organizationId, $row): int {
            ProbeData::context($organizationId, 'pgsql_owner');

            return (int) $owner->table($table)->insertGetId($row);
        });
    }

    /** SQLSTATE de la operación («ok» si no falla), en su propia transacción o punto de guardado. */
    public static function state(\Closure $operation, ?string $connection = null): string
    {
        try {
            DB::connection($connection)->transaction(static fn () => $operation());

            return 'ok';
        } catch (QueryException $e) {
            return (string) $e->errorInfo[0];
        }
    }
}
