<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Organizaciones sintéticas en la tabla REAL `organizations` (paso 0.8). En el 0.8 ningún rol de la aplicación inserta
 * organizaciones (el alta llega con el 1.6): los tests las crean como `horarios_owner`, que por `FORCE` solo escribe la
 * fila de su contexto. Se confirman (las leen otras conexiones) salvo dentro de {@see ProbeData::ownerSandbox()}, así que
 * quien las crea fuera de él llama a {@see self::purge()} al terminar.
 */
final class OrganizationData
{
    public const ORG_A = ProbeData::ORG_A;

    public const ORG_B = ProbeData::ORG_B;

    /** ULID en MINÚSCULAS (DEC-54), determinista. */
    public static function publicId(int $organizationId): string
    {
        return '01k'.str_pad((string) $organizationId, 23, '0', STR_PAD_LEFT);
    }

    public static function create(int $organizationId, string $status = 'activa', ?string $name = null): void
    {
        self::asOwner($organizationId, static fn () => DB::connection('pgsql_owner')->table('organizations')->insert([
            'id' => $organizationId,
            'public_id' => self::publicId($organizationId),
            'name' => $name ?? "Organización Ficticia {$organizationId}",
            'status' => $status,
        ]));
    }

    /** «Organización Ficticia A» y «Organización Ficticia B», activas. */
    public static function createPair(): void
    {
        self::create(self::ORG_A, name: 'Organización Ficticia A');
        self::create(self::ORG_B, name: 'Organización Ficticia B');
    }

    /** Cambia el estado como propietario (único con ese privilegio en el 0.8); el disparador de transiciones rige igual. */
    public static function setStatus(int $organizationId, string $status): void
    {
        self::asOwner($organizationId, static fn () => DB::connection('pgsql_owner')->table('organizations')
            ->where('id', $organizationId)->update(['status' => $status]));
    }

    /** `TRUNCATE` no pasa por RLS: vacía la raíz y lo que dependa de ella. Solo tests. */
    public static function purge(): void
    {
        DB::connection('pgsql_owner')->statement('truncate organizations cascade');
    }

    private static function asOwner(int $organizationId, \Closure $callback): void
    {
        DB::connection('pgsql_owner')->transaction(static function () use ($organizationId, $callback): void {
            ProbeData::context($organizationId, 'pgsql_owner');
            $callback();
        });
    }
}
