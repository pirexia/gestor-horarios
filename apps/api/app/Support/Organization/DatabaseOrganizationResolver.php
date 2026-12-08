<?php

declare(strict_types=1);

namespace App\Support\Organization;

use App\Support\Database\OrganizationSchema;
use App\Support\Database\PlatformConnectionGuard;
use Illuminate\Database\DatabaseManager;
use PDOException;

/**
 * Resolutor real de `public_id` de organización (spec 0.8 DEC-52 y DEC-75, ADR-003 §8; REQ-CORE-073).
 *
 * Usa la conexión del resolutor (`horarios_resolver`: BYPASSRLS y solo `SELECT (id, public_id)` en `organizations`),
 * que la guarda veta en HTTP y en trabajos de organización: solo consola, antes de abrir el contexto. Antes de consultar
 * COMPRUEBA que el rol es exactamente ese: con otro, la RLS de la raíz devolvería cero filas y parecería que la
 * organización no existe. La conexión se cierra al terminar: no se reutiliza dentro del contexto.
 *
 * La comparación es literal: el `public_id` va en minúsculas (DEC-54) y no se normaliza la entrada.
 */
final class DatabaseOrganizationResolver implements OrganizationResolver
{
    public function __construct(private readonly DatabaseManager $db) {}

    public function resolve(string $publicId): ?int
    {
        // Mal formado: no existe, sin abrir la conexión privilegiada.
        if (preg_match('/'.OrganizationSchema::PUBLIC_ID_PATTERN.'/D', $publicId) !== 1) {
            return null;
        }

        try {
            $resolver = $this->db->connection(PlatformConnectionGuard::RESOLVER_CONNECTION);

            // Solo el fallo al CONECTAR (credenciales ausentes o erróneas, servidor inalcanzable) se traduce; un error de
            // una consulta posterior sube tal cual.
            try {
                $resolver->getPdo();
            } catch (PDOException $e) {
                throw OrganizationResolverUnavailable::make($e);
            }

            $role = $resolver->selectOne('select rolname, rolbypassrls, rolsuper from pg_roles where rolname = current_user');
            if ($role === null || ! $role->rolbypassrls || $role->rolsuper || $role->rolname !== PlatformConnectionGuard::RESOLVER_ROLE) {
                throw OrganizationResolverUnavailable::make();
            }

            $row = $resolver->selectOne('select id from '.OrganizationSchema::ROOT_TABLE.' where public_id = ?', [$publicId]);

            return $row === null ? null : (int) $row->id;
        } finally {
            $this->db->purge(PlatformConnectionGuard::RESOLVER_CONNECTION);
        }
    }
}
