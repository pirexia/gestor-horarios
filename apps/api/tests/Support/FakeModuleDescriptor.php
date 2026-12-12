<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Modules\ModuleDescriptor;
use App\Support\Modules\PermissionDeclaration;

/** Descriptor de sonda para los tests del registro de módulos (REQ-CORE-902). */
final readonly class FakeModuleDescriptor implements ModuleDescriptor
{
    /**
     * @param  list<string>  $dependsOn
     * @param  list<PermissionDeclaration>  $permissions
     */
    public function __construct(
        private string $code,
        private bool $essential = true,
        private array $dependsOn = [],
        private array $permissions = [],
    ) {}

    public function code(): string
    {
        return $this->code;
    }

    public function nameKey(): string
    {
        return strtolower($this->code).'.name';
    }

    public function phase(): int
    {
        return 1;
    }

    public function dependsOn(): array
    {
        return $this->dependsOn;
    }

    public function essential(): bool
    {
        return $this->essential;
    }

    public function declaredPermissions(): array
    {
        return $this->permissions;
    }
}
