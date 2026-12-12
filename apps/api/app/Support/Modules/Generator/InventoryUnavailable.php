<?php

declare(strict_types=1);

namespace App\Support\Modules\Generator;

use RuntimeException;

/** No se pudo averiguar lo que ya existe (p. ej. la base de datos no responde): el generador falla en cerrado. */
final class InventoryUnavailable extends RuntimeException {}
