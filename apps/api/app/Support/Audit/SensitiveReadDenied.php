<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Lectura sensible sin usuario (spec 0.9 DEC-121; INV-002): se deniega, sin dato ni fila `read`. Un trabajo en cola con
 * actor estampado cuenta como usuario.
 */
final class SensitiveReadDenied extends AccessDeniedHttpException
{
    public function __construct()
    {
        parent::__construct('');
    }
}
