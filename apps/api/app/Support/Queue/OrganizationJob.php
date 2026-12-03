<?php

declare(strict_types=1);

namespace App\Support\Queue;

/**
 * Marca de categoría: el trabajo en cola es DE ORGANIZACIÓN (ADR-002 §7.2, DEC-35, REQ-CORE-041).
 *
 * Sin métodos. Toda clase propia `ShouldQueue` (job, listener, correo o notificación) implementa exactamente una de
 * las dos marcas, {@see OrganizationJob} o {@see PlatformJob}; un test de arquitectura lo exige. Un trabajo de
 * organización lleva `organization_id` estampado en su payload y el worker lo ejecuta con ese contexto; sin él, falla
 * sin ejecutarse (REQ-CORE-040).
 */
interface OrganizationJob {}
