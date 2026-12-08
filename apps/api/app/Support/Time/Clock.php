<?php

declare(strict_types=1);

namespace App\Support\Time;

use Carbon\CarbonImmutable;

/**
 * Reloj inyectado del código de dominio (INV-011, skill `tiempo-y-turnos`; ADR-004 §13). Interfaz propia, sin PSR-20:
 * `psr/clock` solo es dependencia transitiva y declararla no aporta nada hoy.
 */
interface Clock
{
    /** El instante actual, en UTC. */
    public function now(): CarbonImmutable;
}
