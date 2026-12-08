<?php

declare(strict_types=1);

namespace App\Support\Permissions;

/**
 * Validación en servidor del ámbito con el que un rol concede un permiso (REQ-PERM-003, DEC-64, INV-010). Quien escriba
 * `role_permissions` (o `role_template_permissions`) pasa por aquí: la base de datos solo comprueba que el ámbito sea
 * uno de los cuatro, no que el permiso lo admita.
 *
 * No consulta la base de datos: quien llama aporta `permissions.applicable_scopes` del permiso que concede.
 */
final class PermissionScopes
{
    /**
     * Lanza si `$scope` no está en `$applicableScopes`. Sin ámbitos aplicables (permiso desconocido) no se admite
     * ninguno (denegar por defecto, INV-002).
     *
     * @param  list<string>  $applicableScopes
     *
     * @throws PermissionScopeNotApplicable
     */
    public function assertApplicable(string $permissionKey, array $applicableScopes, string $scope): void
    {
        if (! in_array($scope, $applicableScopes, true)) {
            throw new PermissionScopeNotApplicable($permissionKey, $scope, $applicableScopes);
        }
    }
}
