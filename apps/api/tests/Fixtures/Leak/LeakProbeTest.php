<?php

declare(strict_types=1);

namespace Tests\Fixtures\Leak;

use App\Support\Organization\OrganizationContext;
use Illuminate\Support\Facades\DB;
use ReflectionProperty;
use Tests\TestCase;

/**
 * NO forma parte de la suite (no está en tests/Unit ni en tests/Feature): REQ-CORE-053 lo ejecuta en un proceso
 * aparte para comprobar que la clase base de tests (`Tests\TestCase::tearDown`) hace fallar a un test que deja
 * contexto de organización residual.
 */
final class LeakProbeTest extends TestCase
{
    public function test_leaks_in_memory(): void
    {
        $context = $this->app->make(OrganizationContext::class);
        (new ReflectionProperty($context, 'current'))->setValue($context, 5);

        $this->assertTrue(true);
    }

    public function test_leaks_in_transaction(): void
    {
        DB::beginTransaction();
        DB::select("select set_config('app.organization_id', '5', true)");

        $this->assertTrue(true);
    }

    public function test_is_clean(): void
    {
        $this->assertTrue(true);
    }
}
