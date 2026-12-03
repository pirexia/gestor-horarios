<?php

declare(strict_types=1);

namespace App\Support\Organization;

/**
 * Enumeración de las organizaciones «activas» para el planificador (ADR-002 §6.2, DEC-34, REQ-CORE-010).
 *
 * Devuelve SOLO IDs internos, ordenados; ningún dato de negocio. Es la única vía legítima de recorrer organizaciones
 * (S-02) y se usa con `horarios_platform` (BYPASSRLS): con otra credencial la RLS de la raíz devolvería cero filas y el
 * planificador no haría nada en silencio, así que la implementación comprueba el atributo y lanza
 * {@see ActiveOrganizationsUnavailable}. En el 0.7 «activa» es toda fila de la raíz; el 0.8 (ADR-003) define los estados.
 */
interface ActiveOrganizations
{
    /**
     * @return list<int>
     *
     * @throws ActiveOrganizationsUnavailable
     */
    public function ids(): array;
}
