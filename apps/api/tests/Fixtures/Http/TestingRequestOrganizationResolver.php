<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use App\Support\Organization\RequestOrganizationResolver;
use Illuminate\Http\Request;

/** Resolutor de prueba (DEC-24): solo se registra con APP_ENV=testing y no mira la petición. */
final class TestingRequestOrganizationResolver implements RequestOrganizationResolver
{
    public function __construct(private readonly TestingOrganizationState $state) {}

    public function resolve(Request $request): ?int
    {
        return $this->state->get();
    }
}
