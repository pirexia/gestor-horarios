<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use App\Support\Http\PublicIdResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Modules\Zfix\Domain\Models\FixtureThing;

/**
 * Rutas de prueba del dorado ZFIX para el E2E real (spec 0.10, DEC-145 y DEC-147; REQ-CORE-914). Solo existen en `testing`
 * (las registra `TestingServiceProvider`); sin permisos de negocio ni alias provisionales. Ninguna entrada del cliente
 * salvo el `public_id`.
 */
final class ProbeZfixController
{
    public function __construct(private readonly PublicIdResolver $resolver) {}

    public function store(): JsonResponse
    {
        $thing = FixtureThing::query()->create([]);

        return response()->json(['data' => ['public_id' => $thing->public_id]], 201);
    }

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => FixtureThing::query()->orderBy('id')->get()->map(fn (FixtureThing $t) => ['public_id' => $t->public_id])->all(),
        ]);
    }

    public function show(string $publicId): JsonResponse
    {
        $thing = $this->resolver->resolve(FixtureThing::class, $publicId);

        return response()->json(['data' => ['public_id' => $thing->public_id]]);
    }

    /**
     * Recuento SIN el modelo (`DB::table`): ni `OrganizationScope` ni el `OrganizationBuilder` lo filtran, así que solo lo
     * limita la RLS de PostgreSQL (INV-001, barrera primaria). Es lo que hace rojo el E2E si se quita la política.
     */
    public function rawCount(): JsonResponse
    {
        return response()->json(['data' => ['count' => DB::table('zfix_things')->count()]]);
    }

    /** Recuento de filas `created` de la organización del proceso: la API real aún no consulta `audit_logs` (1.1). */
    public function auditCount(): JsonResponse
    {
        $count = DB::table('audit_logs')->where('auditable_type', 'zfix_thing')->where('event', 'created')->count();

        return response()->json(['data' => ['created' => $count]]);
    }
}
