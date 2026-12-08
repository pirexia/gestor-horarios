<?php

declare(strict_types=1);

namespace App\Support\Audit;

/** Operación de instancia prevista por el gancho previo y consumida por el constructor (ADR-004 §3). */
enum AuditOperation
{
    case Create;
    case Update;
    case Delete;
    case Restore;
}
