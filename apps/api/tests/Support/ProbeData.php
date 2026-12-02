<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Organization\OrganizationContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Models\ProbeParent;

/**
 * Datos sintéticos de las tablas de sonda (spec §10): «Organización Ficticia A» y «Organización Ficticia B» con
 * filas equivalentes (mismos códigos, mismo número de filas). Nunca datos reales.
 */
final class ProbeData
{
    public const ORG_A = 101;

    public const ORG_B = 202;

    /** Centinela sintético: se busca en payloads, excepciones, caché y respuestas. */
    public const SENTINEL_A = 'CENTINELA-SINTETICO-ORG-A';

    public const SENTINEL_B = 'CENTINELA-SINTETICO-ORG-B';

    public const CODES = ['P-1', 'P-2', 'P-3'];

    /** Verdadero si un test fijó el contexto con el atajo crudo `context()`: el TestCase base lo limpia sin quejarse. */
    private static bool $rawContextUsed = false;

    /** ULID válido (DEC-21, DEC-23) y determinista de una organización de sonda. */
    public static function organizationPublicId(int $organizationId): string
    {
        return '01K'.str_pad((string) $organizationId, 23, '0', STR_PAD_LEFT);
    }

    /** ULID válido y determinista de la fila `$index` de la tabla padre de una organización. */
    public static function parentPublicId(int $organizationId, int $index): string
    {
        return '01J'.str_pad($organizationId.$index, 23, '0', STR_PAD_LEFT);
    }

    /**
     * Da de alta las dos organizaciones de sonda con `horarios_platform` (la raíz tiene RLS; el alta va por plataforma,
     * ADR-002 §3). Idempotente: las filas persisten entre tests y desaparecen con `migrate:fresh`.
     */
    public static function seedOrganizations(): void
    {
        $platform = DB::connection('pgsql_platform');
        foreach ([self::ORG_A => 'Organización Ficticia A', self::ORG_B => 'Organización Ficticia B'] as $id => $name) {
            $platform->table('probe_organizations')->insertOrIgnore([
                'id' => $id, 'public_id' => self::organizationPublicId($id), 'name' => $name,
            ]);
        }
    }

    /** Limpia el contexto crudo si el test lo usó. Devuelve si lo había usado. */
    public static function clearRawContext(): bool
    {
        $used = self::$rawContextUsed;
        self::$rawContextUsed = false;

        if ($used) {
            try {
                DB::select("select set_config('app.organization_id', '', true)");
            } catch (\Throwable) {
                // Transacción abortada por el propio test: se revierte al terminar.
            }
        }

        return $used;
    }

    /** Fija el contexto de organización en la transacción en curso (equivale a SET LOCAL; sin organización: limpia). */
    public static function context(?int $organizationId, ?string $connection = null): void
    {
        self::$rawContextUsed = true;
        DB::connection($connection)->select(
            "select set_config('app.organization_id', ?, true)",
            [$organizationId === null ? '' : (string) $organizationId],
        );
    }

    /** Ejecuta un bloque con el contexto indicado y restaura el anterior (limpio) al salir. */
    public static function within(?int $organizationId, Closure $callback): mixed
    {
        self::context($organizationId);

        try {
            return $callback();
        } finally {
            self::context(null);
        }
    }

    /** Siembra A y B con filas equivalentes. Cada inserción va con el contexto de su organización y SIN la columna. */
    public static function seed(): void
    {
        self::seedOrganizations();
        foreach ([self::ORG_A => self::SENTINEL_A, self::ORG_B => self::SENTINEL_B] as $org => $sentinel) {
            self::context($org);
            foreach (self::CODES as $i => $code) {
                $parentId = DB::table('probe_parents')->insertGetId([
                    'public_id' => self::parentPublicId($org, $i),
                    'code' => $code,
                    'secret_note' => $sentinel,
                ]);
                DB::table('probe_children')->insert(['parent_id' => $parentId, 'label' => "hijo de {$code}"]);
            }
        }
        self::context(null);
    }

    /**
     * Siembra A y B con los modelos de organización, dentro de `runFor()` (transacciones reales). Sirve en los tests sin
     * transacción exterior, donde el atajo crudo `seed()` no funciona (`set_config` local fuera de una transacción).
     */
    public static function seedWithModels(): void
    {
        self::seedOrganizations();
        foreach ([self::ORG_A => self::SENTINEL_A, self::ORG_B => self::SENTINEL_B] as $org => $sentinel) {
            app(OrganizationContext::class)->runFor($org, function () use ($org, $sentinel): void {
                foreach (self::CODES as $i => $code) {
                    $parent = ProbeParent::query()->create([
                        'public_id' => self::parentPublicId($org, $i), 'code' => $code, 'secret_note' => $sentinel,
                    ]);
                    $parent->children()->create(['label' => "hijo de {$code}"]);
                }
            });
        }
    }

    /** Fila de una tabla de sonda leída con `horarios_platform` (BYPASSRLS): verificación fuera del contexto. */
    public static function platformRows(string $table, string $where = '1=1'): array
    {
        return DB::connection('pgsql_platform')->select("select * from {$table} where {$where} order by id");
    }

    /** @return list<int> */
    public static function organizationsSeen(string $table): array
    {
        return array_map(
            static fn (object $r): int => (int) $r->organization_id,
            DB::select("select distinct organization_id from {$table} order by 1"),
        );
    }

    /**
     * Ejecuta un bloque como `horarios_owner` dentro de una transacción que SIEMPRE se revierte: sirve para crear
     * tablas y vistas malas (detectores del catálogo) sin dejar rastro. La conexión por defecto es la del owner
     * durante el bloque, porque el ayudante de migración usa la conexión por defecto.
     */
    public static function ownerSandbox(Closure $callback): mixed
    {
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_owner');
        DB::connection('pgsql_owner')->beginTransaction();

        try {
            return $callback();
        } finally {
            DB::connection('pgsql_owner')->rollBack();
            DB::setDefaultConnection($previous);
        }
    }
}
