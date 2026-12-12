<?php

declare(strict_types=1);

namespace App\Support\Modules;

/** Un permiso que un módulo declara en su descriptor, con los ámbitos en que puede concederse (spec 0.10, DEC-130). */
final readonly class PermissionDeclaration
{
    /**
     * @param  list<string>  $applicableScopes  subconjunto no vacío de {@see ModuleRegistry::SCOPES}
     */
    public function __construct(public string $key, public array $applicableScopes) {}
}
