<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Privilegios EXPLÍCITOS de las tablas de sonda (spec 0.8 DEC-82 y §5.6): el script de roles ya no concede nada por
 * defecto. La sonda traduce y enumera con la plataforma (DEC-23), así que `horarios_app` y `horarios_platform` reciben el
 * DML completo (como antes, cuando salía de los valores por defecto) y el uso de la secuencia de `id`. Solo en tests.
 */
final class ProbeGrants
{
    public static function grant(string ...$tables): void
    {
        foreach ($tables as $table) {
            DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO horarios_app, horarios_platform");
            $sequence = DB::selectOne('select pg_get_serial_sequence(?, ?) as name', [$table, 'id'])?->name;
            if (is_string($sequence)) {
                DB::statement("GRANT USAGE ON SEQUENCE {$sequence} TO horarios_app, horarios_platform");
            }
        }
    }
}
