<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

/**
 * Estado del SERVIDOR que dice qué usuario actúa en las rutas de prueba (patrón de DEC-24): lo fija el test; nunca la
 * petición.
 */
final class TestingAuditActorState
{
    private ?int $userId = null;

    public function set(?int $userId): void
    {
        $this->userId = $userId;
    }

    public function get(): ?int
    {
        return $this->userId;
    }
}
