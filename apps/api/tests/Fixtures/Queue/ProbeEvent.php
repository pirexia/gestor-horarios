<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

/** Evento de prueba que atiende el listener en cola. */
final class ProbeEvent
{
    public function __construct(public readonly int $parentId = 0) {}
}
