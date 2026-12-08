<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use DomainException;

/** El permiso no admite el ámbito con el que se intenta conceder (REQ-PERM-003). Mensaje técnico, no es texto de interfaz. */
final class PermissionScopeNotApplicable extends DomainException
{
    /** @param  list<string>  $applicableScopes */
    public function __construct(
        public readonly string $permissionKey,
        public readonly string $scope,
        public readonly array $applicableScopes,
    ) {
        parent::__construct("El permiso «{$permissionKey}» no admite el ámbito «{$scope}».");
    }
}
