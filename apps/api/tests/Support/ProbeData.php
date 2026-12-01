<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;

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

    /** Fija el contexto de organización en la transacción en curso (equivale a SET LOCAL; sin organización: limpia). */
    public static function context(?int $organizationId, ?string $connection = null): void
    {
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
        foreach ([self::ORG_A => self::SENTINEL_A, self::ORG_B => self::SENTINEL_B] as $org => $sentinel) {
            self::context($org);
            foreach (self::CODES as $i => $code) {
                $parentId = DB::table('probe_parents')->insertGetId([
                    'public_id' => sprintf('%02d%s%02d', $org % 100, 'PROBE00000000000000000', $i),
                    'code' => $code,
                    'secret_note' => $sentinel,
                ]);
                DB::table('probe_children')->insert(['parent_id' => $parentId, 'label' => "hijo de {$code}"]);
            }
        }
        self::context(null);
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
