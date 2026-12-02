<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use Illuminate\Http\JsonResponse;
use Tests\Fixtures\Models\ProbeParent;

/** Rutas de prueba del aislamiento (spec §10): listado y detalle de la tabla padre, siempre bajo el contexto. */
final class ProbeParentController
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => ProbeParent::query()->orderBy('id')->get(['public_id', 'code', 'secret_note'])->all(),
        ]);
    }

    public function show(string $publicId): JsonResponse
    {
        $parent = ProbeParent::query()->where('public_id', $publicId)->firstOrFail();

        return response()->json(['data' => $parent->only(['public_id', 'code', 'secret_note'])]);
    }
}
