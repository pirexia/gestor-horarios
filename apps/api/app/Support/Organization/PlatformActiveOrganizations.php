<?php

declare(strict_types=1);

namespace App\Support\Organization;

use App\Support\Database\PlatformConnectionGuard;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Base de los enumeradores (el de la sonda en los tests; {@see DatabaseActiveOrganizations} sobre `organizations`): abre la conexión de
 * plataforma, COMPRUEBA que su rol tiene `BYPASSRLS` y solo entonces delega la consulta de la raíz (DEC-34, REQ-CORE-010).
 */
abstract class PlatformActiveOrganizations implements ActiveOrganizations
{
    public function __construct(private readonly DatabaseManager $db) {}

    public function ids(): array
    {
        $platform = $this->db->connection(PlatformConnectionGuard::CONNECTION);

        // Exige el rol exacto de plataforma: BYPASSRLS, sin superusuario y con el nombre de la guarda (no cualquier rol con el atributo).
        $role = $platform->selectOne('select rolname, rolbypassrls, rolsuper from pg_roles where rolname = current_user');
        if ($role === null || ! $role->rolbypassrls || $role->rolsuper || $role->rolname !== PlatformConnectionGuard::ROLE) {
            throw ActiveOrganizationsUnavailable::withoutBypassRls();
        }

        $ids = array_map(intval(...), $this->enumerate($platform));
        sort($ids);

        return $ids;
    }

    /**
     * Los IDs internos de las organizaciones activas, leídos de la raíz con la conexión de plataforma.
     *
     * @return list<int>
     */
    abstract protected function enumerate(ConnectionInterface $platform): array;
}
