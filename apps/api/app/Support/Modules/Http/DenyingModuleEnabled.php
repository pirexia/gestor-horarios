<?php

declare(strict_types=1);

namespace App\Support\Modules\Http;

/**
 * Alias provisional `module-enabled` (DEC-131). Lo SUSTITUYE el paso 1.1 (CORE: activación de módulos por organización,
 * DEC-70). Hasta entonces toda ruta con `module-enabled:<código>` responde 403.
 */
final class DenyingModuleEnabled extends DenyingMiddleware
{
    protected function message(): string
    {
        return __('modules.denied.module_disabled');
    }
}
