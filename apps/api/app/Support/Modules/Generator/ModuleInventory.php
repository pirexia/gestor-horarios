<?php

declare(strict_types=1);

namespace App\Support\Modules\Generator;

use App\Support\Modules\ModuleDescriptor;

/**
 * Lo que el generador necesita saber de lo que ya existe (spec 0.10 §5.1): módulos registrados, tablas y alias de auditoría.
 * Es un contrato para que la validación no dependa de cómo se averigua (y para regenerar el *fixture* dorado sin que su
 * propia presencia lo rechace, REQ-CORE-911).
 */
interface ModuleInventory
{
    /** @return array<string, ModuleDescriptor> por código */
    public function modules(): array;

    /**
     * Tablas que existen en el catálogo de la base de datos, en alguna migración del proyecto o entre las compartidas.
     *
     * @return list<string>
     *
     * @throws InventoryUnavailable si el catálogo no se puede consultar
     */
    public function tables(): array;

    /** @return list<string> alias de auditoría ya registrados */
    public function aliases(): array;
}
