<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/** Lectura del rastro en los tests de auditoría (paso 0.9). Datos sintéticos. */
final class AuditData
{
    /**
     * Filas de `audit_logs` de una organización, en orden de inserción, con `changes` y `context` decodificados. Lee dentro
     * de su contexto: la RLS decide qué se ve.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(int $organizationId, ?string $type = null): array
    {
        return inOrganization($organizationId, static function () use ($type): array {
            $query = DB::table('audit_logs')->orderBy('id');
            if ($type !== null) {
                $query->where('auditable_type', $type);
            }

            return $query->get()->map(static function (object $row): array {
                $row = (array) $row;
                foreach (['changes', 'context'] as $column) {
                    $row[$column] = $row[$column] === null ? null : json_decode($row[$column], true);
                    // `jsonb` no conserva el orden de las claves.
                    if (is_array($row[$column])) {
                        ksort($row[$column]);
                    }
                }

                return $row;
            })->all();
        });
    }

    /** @return list<string> */
    public static function events(int $organizationId, ?string $type = null): array
    {
        return array_column(self::rows($organizationId, $type), 'event');
    }

    /** @return array<string, mixed> */
    public static function last(int $organizationId): array
    {
        $rows = self::rows($organizationId);

        return $rows === [] ? [] : $rows[array_key_last($rows)];
    }
}
