<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use Illuminate\Http\JsonResponse;
use Tests\Fixtures\Models\FixtureBranch;

/** Rutas de prueba sobre la tabla REAL `branches` (paso 0.8, DEC-74; REQ-CORE-082): listado y detalle bajo el contexto. */
final class ProbeBranchController
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => FixtureBranch::query()->orderBy('code')->get(['public_id', 'code', 'name'])->all(),
        ]);
    }

    public function show(string $publicId): JsonResponse
    {
        $branch = FixtureBranch::query()->where('public_id', $publicId)->firstOrFail();

        return response()->json(['data' => $branch->only(['public_id', 'code', 'name'])]);
    }
}
