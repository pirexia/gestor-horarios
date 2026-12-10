<?php

declare(strict_types=1);

namespace App\Support\Audit;

/**
 * Procedencia de una ejecución de plataforma, tomada al empezar: la fila de fin la escribe cuando el marco de ejecución
 * del comando ya se ha retirado, y debe llevar la misma correlación y el mismo origen que la de inicio (DEC-101).
 */
final readonly class PlatformAuditStamp
{
    public function __construct(
        public string $actorType,
        public string $origin,
        public ?string $command,
        public string $requestId,
    ) {}
}
