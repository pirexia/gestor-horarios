<?php

declare(strict_types=1);

namespace App\Support\Modules;

/** Reglas que valida el registro de módulos (spec 0.10 §5.3, REQ-CORE-902). */
enum ModuleRule: string
{
    case DuplicateCode = 'duplicate_code';
    case CodeFormat = 'code_format';
    case UnknownDependency = 'unknown_dependency';
    case DependencyCycle = 'dependency_cycle';
    case EssentialDependsOnOptional = 'essential_depends_on_optional';
    case PermissionKeyFormat = 'permission_key_format';
    case PermissionKeyPrefix = 'permission_key_prefix';
    case ScopesEmpty = 'scopes_empty';
    case ScopeUnknown = 'scope_unknown';
}
