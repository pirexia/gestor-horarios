<?php

declare(strict_types=1);

namespace App\Support\Modules;

/**
 * Contrato del descriptor de un módulo (spec 0.10, DEC-130; REQ-CORE-902). Lo implementa una clase del propio módulo y su
 * proveedor la registra en {@see ModuleRegistry}. El 1.1 sincronizará con él los catálogos `modules` y `permissions` sin
 * cambiar este contrato; el 0.10 NO escribe en base de datos (DEC-55).
 */
interface ModuleDescriptor
{
    /** Código del catálogo de módulos: `^[A-Z]{2,8}$` (DEC-129). */
    public function code(): string;

    /** Clave de idioma del nombre del módulo (`<código en minúsculas>.name`, DEC-141). */
    public function nameKey(): string;

    /** Fase del plan en la que nace el módulo. */
    public function phase(): int;

    /** @return list<string> códigos de los módulos de los que depende */
    public function dependsOn(): array;

    /** Un módulo esencial no se puede desactivar por organización y no depende de uno que sí. */
    public function essential(): bool;

    /**
     * Permisos que declara (clave `modulo.recurso.accion`, con el código del módulo en minúsculas como prefijo, y ámbitos
     * aplicables, nunca vacíos: el ámbito no es opcional, INV-002).
     *
     * @return list<PermissionDeclaration>
     */
    public function declaredPermissions(): array;
}
