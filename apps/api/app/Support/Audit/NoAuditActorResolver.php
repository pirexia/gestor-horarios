<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Illuminate\Http\Request;

/** Hasta el 1.2 la aplicación no autentica a nadie: toda petición es de actor `sistema` (spec 0.9 §1.1). */
final class NoAuditActorResolver implements AuditActorResolver
{
    public function resolve(Request $request): ?int
    {
        return null;
    }
}
