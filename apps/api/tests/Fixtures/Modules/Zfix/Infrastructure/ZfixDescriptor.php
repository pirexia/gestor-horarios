<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Zfix\Infrastructure;

use App\Support\Modules\ModuleDescriptor;
use App\Support\Modules\PermissionDeclaration;

/**
 * Descriptor del módulo ZFIX (DEC-130). Generado por `make:module` (stubs v1, spec 0.10). No declara
 * permisos: los añade la especificación del módulo, cada uno con sus ámbitos aplicables.
 */
final readonly class ZfixDescriptor implements ModuleDescriptor
{
    public function code(): string
    {
        return 'ZFIX';
    }

    public function nameKey(): string
    {
        return 'zfix.name';
    }

    public function phase(): int
    {
        return 0;
    }

    /** @return list<string> */
    public function dependsOn(): array
    {
        return [];
    }

    public function essential(): bool
    {
        return false;
    }

    /** @return list<PermissionDeclaration> */
    public function declaredPermissions(): array
    {
        return [];
    }
}
