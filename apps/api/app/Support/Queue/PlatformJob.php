<?php

declare(strict_types=1);

namespace App\Support\Queue;

/**
 * Marca de categoría: el trabajo en cola es DE PLATAFORMA (ADR-002 §7.2, DEC-35, REQ-CORE-041).
 *
 * Solo en clases job (no en listeners, correos ni notificaciones, que viajan en envoltorios del framework y son siempre
 * de organización). Corre sin contexto de organización y es el único trabajo que puede usar la conexión de plataforma. En
 * ejecución decide la lista cerrada `organizations.platform_jobs`, no esta marca: el test de arquitectura garantiza que
 * ambas coinciden.
 */
interface PlatformJob {}
