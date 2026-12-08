<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Filas sintéticas de las tablas reales del núcleo (paso 0.8). Nunca datos reales. */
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

    /** Rol propio.  @param  array<string, mixed>  $overrides */
    public static function role(array $overrides = []): array
    {
        return $overrides + ['public_id' => self::publicId(), 'name' => 'Rol Ficticio'];
    }

    /** Rol de sistema (solo lo escribe `horarios_owner`, DEC-79). */
    public static function systemRole(string $systemKey = 'empleado'): array
    {
        return ['public_id' => self::publicId(), 'system_key' => $systemKey, 'name_key' => "roles.system.{$systemKey}"];
    }

    /** @param  array<string, mixed>  $overrides */
    public static function assignment(int $userId, int $roleId, array $overrides = []): array
    {
        return $overrides + [
            'public_id' => self::publicId(), 'user_id' => $userId, 'role_id' => $roleId, 'anchor_type' => 'organizacion',
        ];
    }

    /**
     * Fila de auditoría de actor `sistema`. `occurred_at` fijo dentro de la partición 2026.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function auditLog(array $overrides = []): array
    {
        return $overrides + [
            'occurred_at' => '2026-12-08 10:00:00+00', 'actor_type' => 'sistema', 'event' => 'fic.evento',
            'auditable_type' => 'fic_objeto', 'auditable_id' => 1,
        ];
    }

    /**
     * Módulo ficticio CONFIRMADO en el catálogo; se borra con {@see self::purgePermissions()}.
     *
     * @return int el `id` del módulo
     */
    public static function module(string $code = 'FIC'): int
    {
        $owner = DB::connection('pgsql_owner');
        $owner->table('modules')->insertOrIgnore(['code' => $code, 'name_key' => 'modules.'.strtolower($code), 'phase' => 0, 'essential' => false]);

        return (int) $owner->table('modules')->where('code', $code)->value('id');
    }

    /**
     * Módulo y permiso ficticios CONFIRMADOS en los catálogos (los lee `horarios_app` desde otra conexión). Quien los crea
     * llama a {@see self::purgePermissions()} al terminar, después de vaciar las organizaciones.
     *
     * @return int el `id` del permiso
     */
    public static function permission(string $key = 'fic.cuadrante.ver', string $scopes = '{organizacion,branch,equipo,propio}'): int
    {
        $owner = DB::connection('pgsql_owner');
        $owner->table('modules')->insertOrIgnore(['code' => 'FIC', 'name_key' => 'modules.fic', 'phase' => 0, 'essential' => false]);

        return (int) $owner->selectOne(
            'insert into permissions (key, module_id, applicable_scopes) values (?, (select id from modules where code = ?), ?::text[]) returning id',
            [$key, 'FIC', $scopes],
        )->id;
    }

    public static function purgePermissions(): void
    {
        $owner = DB::connection('pgsql_owner');
        $owner->delete("delete from permissions where module_id in (select id from modules where code = 'FIC')");
        $owner->delete("delete from modules where code = 'FIC'");
    }

    /**
     * Concede temporalmente privilegios que un rol NO tiene, para que lo que rechace sea el disparador y no el privilegio.
     * Tiene que confirmarse (lo usa otra conexión), así que se retira siempre al salir. Si el rol ya tiene alguno, lanza
     * sin tocar nada: retirarlo después taparía ese exceso a los demás tests.
     *
     * @param  list<array{string, string, string}>  $grants  [rol, objeto, privilegios separados por comas]; `usage` es de secuencia
     */
    public static function withGrants(array $grants, \Closure $callback): void
    {
        $owner = DB::connection('pgsql_owner');
        foreach ($grants as [$role, $object, $privileges]) {
            foreach (explode(',', $privileges) as $privilege) {
                $function = trim($privilege) === 'usage' ? 'has_sequence_privilege' : 'has_table_privilege';
                if ($owner->selectOne("select {$function}(?, ?, ?) as ok", [$role, $object, trim($privilege)])->ok) {
                    throw new \RuntimeException("{$role} ya tiene {$privilege} sobre {$object}");
                }
            }
        }

        $sql = static fn (string $role, string $object, string $privileges): string => "{$privileges} on ".($privileges === 'usage' ? 'sequence ' : '').$object;
        try {
            foreach ($grants as [$role, $object, $privileges]) {
                $owner->statement('grant '.$sql($role, $object, $privileges)." to {$role}");
            }
            $callback();
        } finally {
            foreach ($grants as [$role, $object, $privileges]) {
                $owner->statement('revoke '.$sql($role, $object, $privileges)." from {$role}");
            }
        }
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
