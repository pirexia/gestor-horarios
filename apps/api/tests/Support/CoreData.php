<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Filas sintéticas de las tablas reales del núcleo (`branches`, `people`; paso 0.8). Nunca datos reales. */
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

    /**
     * Siembra una fila CONFIRMADA como `horarios_owner` (se borra con {@see OrganizationData::purge()}): no deja en la
     * transacción del test el bloqueo consultivo que impediría después cambiar el estado de la organización.
     *
     * @param  array<string, mixed>  $row
     */
    public static function seed(string $table, int $organizationId, array $row): void
    {
        $owner = DB::connection('pgsql_owner');
        $owner->transaction(static function () use ($owner, $table, $organizationId, $row): void {
            ProbeData::context($organizationId, 'pgsql_owner');
            $owner->table($table)->insert($row);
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
