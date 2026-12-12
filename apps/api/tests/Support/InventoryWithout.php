<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Modules\Generator\ModuleInventory;

/**
 * Inventario real SIN un módulo (su código, su tabla y su alias): sirve para regenerar el *fixture* dorado, que ya está
 * registrado en la suite y que el generador rechazaría por duplicado (REQ-CORE-911).
 */
final readonly class InventoryWithout implements ModuleInventory
{
    public function __construct(private ModuleInventory $inner, private string $code, private string $table, private string $alias) {}

    public function modules(): array
    {
        return array_diff_key($this->inner->modules(), [$this->code => true]);
    }

    public function tables(): array
    {
        return array_values(array_diff($this->inner->tables(), [$this->table]));
    }

    public function aliases(): array
    {
        return array_values(array_diff($this->inner->aliases(), [$this->alias]));
    }
}
