<?php

declare(strict_types=1);

namespace App\Support\Modules;

use Illuminate\Container\Attributes\Singleton;

/**
 * Registro EN MEMORIA de los módulos descubiertos (spec 0.10 §5.3, DEC-130; REQ-CORE-902). Cada proveedor registra su
 * descriptor al arrancar. Valida cada descriptor al registrarlo y la coherencia del conjunto (dependencias, ciclos,
 * esenciales) cuando todos están registrados: {@see assertCoherent()}, que `AppServiceProvider::boot()` ejecuta.
 *
 * NO escribe en `modules` ni en `permissions` (DEC-55): la sincronización de los catálogos es del 1.1 y no cambia este
 * contrato.
 *
 * `#[Singleton]`: los proveedores de módulo se registran ANTES que `AppServiceProvider` (`withProviders()` va delante de
 * `bootstrap/providers.php`) y su `register()` ya necesita este registro; sin el atributo, el contenedor resolvería otra
 * instancia y el descriptor se perdería (hallazgo de la entrega 2, REQ-CORE-901).
 */
#[Singleton]
final class ModuleRegistry
{
    public const CODE_PATTERN = '/^[A-Z]{2,8}$/D';

    public const PERMISSION_KEY_PATTERN = '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D';

    /** Ámbitos de un permiso (skill `permisos-y-roles`). */
    public const SCOPES = ['organizacion', 'branch', 'equipo', 'propio'];

    /** @var array<string, ModuleDescriptor> por código */
    private array $modules = [];

    /** @throws InvalidModuleDescriptor */
    public function register(ModuleDescriptor $descriptor): void
    {
        $code = $descriptor->code();

        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw new InvalidModuleDescriptor($code, ModuleRule::CodeFormat);
        }
        if (isset($this->modules[$code])) {
            throw new InvalidModuleDescriptor($code, ModuleRule::DuplicateCode);
        }

        foreach ($descriptor->declaredPermissions() as $permission) {
            $this->assertPermission($code, $permission);
        }

        $this->modules[$code] = $descriptor;
    }

    /**
     * Dependencias que existen, sin ciclos, y un esencial que no depende de uno que no lo es. Falla con un error tipado.
     *
     * @throws InvalidModuleDescriptor
     */
    public function assertCoherent(): void
    {
        foreach ($this->modules as $code => $descriptor) {
            foreach ($descriptor->dependsOn() as $dependency) {
                $target = $this->modules[$dependency] ?? null;
                if ($target === null) {
                    throw new InvalidModuleDescriptor($code, ModuleRule::UnknownDependency, $dependency);
                }
                if ($descriptor->essential() && ! $target->essential()) {
                    throw new InvalidModuleDescriptor($code, ModuleRule::EssentialDependsOnOptional, $dependency);
                }
            }
        }

        foreach (array_keys($this->modules) as $code) {
            $cycle = $this->cycleFrom($code, [$code]);
            if ($cycle !== null) {
                throw new InvalidModuleDescriptor($code, ModuleRule::DependencyCycle, implode(' > ', $cycle));
            }
        }
    }

    public function has(string $code): bool
    {
        return isset($this->modules[$code]);
    }

    /** @return array<string, ModuleDescriptor> por código, en orden de registro */
    public function all(): array
    {
        return $this->modules;
    }

    private function assertPermission(string $module, PermissionDeclaration $permission): void
    {
        if (preg_match(self::PERMISSION_KEY_PATTERN, $permission->key) !== 1) {
            throw new InvalidModuleDescriptor($module, ModuleRule::PermissionKeyFormat, $permission->key);
        }
        if (! str_starts_with($permission->key, strtolower($module).'.')) {
            throw new InvalidModuleDescriptor($module, ModuleRule::PermissionKeyPrefix, $permission->key);
        }
        if ($permission->applicableScopes === []) {
            throw new InvalidModuleDescriptor($module, ModuleRule::ScopesEmpty, $permission->key);
        }
        foreach ($permission->applicableScopes as $scope) {
            if (! in_array($scope, self::SCOPES, true)) {
                throw new InvalidModuleDescriptor($module, ModuleRule::ScopeUnknown, $permission->key.': '.$scope);
            }
        }
    }

    /**
     * @param  list<string>  $path  camino recorrido hasta aquí (el primero es el módulo de partida)
     * @return list<string>|null el ciclo que vuelve al módulo de partida, o `null` si no hay
     */
    private function cycleFrom(string $start, array $path): ?array
    {
        $current = $path[array_key_last($path)];

        foreach ($this->modules[$current]->dependsOn() as $dependency) {
            if ($dependency === $start) {
                return [...$path, $start];
            }
            if (in_array($dependency, $path, true) || ! isset($this->modules[$dependency])) {
                continue;   // un ciclo que no pasa por el de partida lo detecta su propia iteración
            }
            $found = $this->cycleFrom($start, [...$path, $dependency]);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
