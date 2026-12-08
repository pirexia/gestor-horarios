<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use App\Support\Audit\AuditActorResolver;
use Illuminate\Http\Request;

/** Resolutor de actor de prueba (spec 0.9 §1.1): solo lo registra la suite y no mira la petición. */
final class TestingAuditActorResolver implements AuditActorResolver
{
    public function __construct(private readonly TestingAuditActorState $state) {}

    public function resolve(Request $request): ?int
    {
        return $this->state->get();
    }
}
