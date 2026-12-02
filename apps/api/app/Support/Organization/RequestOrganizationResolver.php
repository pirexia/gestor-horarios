<?php

declare(strict_types=1);

namespace App\Support\Organization;

use Illuminate\Http\Request;

/**
 * Decide la organización de una petición HTTP (DEC-06, DEC-24). Nunca la toma de la petición del cliente
 * (D-36: ni ruta, ni cabecera, ni formulario). En el 0.7, solo existe el resolutor de prueba (estado del servidor);
 * el real (sesión) llega en el 1.2. Sin organización devuelve `null`.
 */
interface RequestOrganizationResolver
{
    public function resolve(Request $request): ?int;
}
