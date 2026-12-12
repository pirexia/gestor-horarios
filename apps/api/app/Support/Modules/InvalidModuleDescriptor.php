<?php

declare(strict_types=1);

namespace App\Support\Modules;

use InvalidArgumentException;

/**
 * Descriptor de módulo inválido (REQ-CORE-902): error tipado que nombra el módulo y la regla incumplida. El mensaje va
 * traducido (INV-009) y el arranque de la aplicación falla con él.
 */
final class InvalidModuleDescriptor extends InvalidArgumentException
{
    public function __construct(public readonly string $module, public readonly ModuleRule $rule, public readonly string $detail = '')
    {
        $replace = ['module' => $module, 'detail' => $detail];

        parent::__construct(match ($rule) {
            ModuleRule::DuplicateCode => __('modules.registry.duplicate_code', $replace),
            ModuleRule::CodeFormat => __('modules.registry.code_format', $replace),
            ModuleRule::UnknownDependency => __('modules.registry.unknown_dependency', $replace),
            ModuleRule::DependencyCycle => __('modules.registry.dependency_cycle', $replace),
            ModuleRule::EssentialDependsOnOptional => __('modules.registry.essential_depends_on_optional', $replace),
            ModuleRule::PermissionKeyFormat => __('modules.registry.permission_key_format', $replace),
            ModuleRule::PermissionKeyPrefix => __('modules.registry.permission_key_prefix', $replace),
            ModuleRule::ScopesEmpty => __('modules.registry.scopes_empty', $replace),
            ModuleRule::ScopeUnknown => __('modules.registry.scope_unknown', $replace),
        });
    }
}
