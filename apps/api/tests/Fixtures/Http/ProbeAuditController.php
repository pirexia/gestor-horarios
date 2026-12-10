<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use App\Support\Audit\AuditRecorder;
use App\Support\Http\PublicIdResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Modules\Auditoria\Infrastructure\AuditoriaAudit;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;

/**
 * Rutas de prueba de la auditoría (paso 0.9, spec §11.3; REQ-CORE-085, 089, 091 y 092). Datos sintéticos y sin ninguna
 * entrada del cliente salvo el `public_id`.
 */
final class ProbeAuditController
{
    public function __construct(private readonly PublicIdResolver $resolver) {}

    public function store(): JsonResponse
    {
        $item = AuditItem::query()->create(['name' => 'Elemento de prueba']);

        return response()->json(['data' => ['public_id' => $item->public_id]], 201);
    }

    public function update(string $publicId): JsonResponse
    {
        $this->item($publicId)->update(['name' => 'Elemento modificado']);

        return response()->json(['data' => ['public_id' => $publicId]]);
    }

    /** Serialización ordinaria: nunca lleva el atributo sensible. */
    public function show(string $publicId): JsonResponse
    {
        return response()->json(['data' => $this->item($publicId)]);
    }

    public function sensitive(string $publicId, AuditRecorder $recorder): JsonResponse
    {
        $item = $this->item($publicId);
        $recorder->recordRead($item, AuditoriaAudit::PURPOSE);

        return response()->json(['data' => ['public_id' => $publicId, 'sensitive_note' => $item->getAttribute('sensitive_note')]]);
    }

    /** El error de programación que el mecanismo debe frenar: devolver el atributo sin `recordRead`. */
    public function unrecorded(string $publicId): JsonResponse
    {
        return response()->json(['data' => ['sensitive_note' => $this->item($publicId)->getAttribute('sensitive_note')]]);
    }

    /** `firstOrFail()` suelto: lo prohíbe T-17 en app/, y aquí hace de sonda de la red de seguridad (issue #99). */
    public function orFail(string $publicId): JsonResponse
    {
        return response()->json(['data' => AuditItem::query()->where('public_id', $publicId)->firstOrFail()]);
    }

    /** Rastro de un elemento visible, para el E2E: la API real aún no consulta `audit_logs` (1.1). */
    public function trail(string $publicId): JsonResponse
    {
        $rows = DB::table('audit_logs')
            ->where('auditable_type', 'fixture_item')
            ->where('auditable_id', $this->item($publicId)->getKey())
            ->orderBy('id')
            ->get(['event', 'actor_type', 'actor_user_id', 'request_id']);

        return response()->json(['data' => $rows]);
    }

    private function item(string $publicId): AuditItem
    {
        return $this->resolver->resolve(AuditItem::class, $publicId);
    }
}
