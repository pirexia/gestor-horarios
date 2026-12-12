<?php

declare(strict_types=1);

namespace App\Support\Modules;

/**
 * Marca del proveedor de un módulo que expone su descriptor (DEC-130, DEC-138). El proveedor lo registra en
 * {@see ModuleRegistry} en su `register()`; la regla de estructura (REQ-CORE-910) exige que lo implemente.
 */
interface DescribesModule
{
    public function moduleDescriptor(): ModuleDescriptor;
}
