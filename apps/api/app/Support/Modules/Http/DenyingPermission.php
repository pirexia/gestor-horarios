<?php

declare(strict_types=1);

namespace App\Support\Modules\Http;

/**
 * Alias provisional `permission` (DEC-131). Lo SUSTITUYE el paso 1.5 (PERM: resolutores de ámbito, política de
 * autorización). Hasta entonces toda ruta con `permission:<clave>` responde 403.
 */
final class DenyingPermission extends DenyingMiddleware
{
    protected function message(): string
    {
        return __('modules.denied.permission');
    }
}
