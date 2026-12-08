<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Illuminate\Http\Request;

/**
 * Usuario que actúa en una petición HTTP (spec 0.9 DEC-102; ADR-004 §6). Se consulta al registrar, no al empezar la
 * petición, porque la autenticación (1.2) ocurre después del *middleware* global que abre la ejecución.
 */
interface AuditActorResolver
{
    /** ID interno del usuario autenticado, o `null` si la petición no tiene usuario (actor `sistema`). */
    public function resolve(Request $request): ?int;
}
