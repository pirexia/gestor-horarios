<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use Illuminate\Routing\Controller;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;

/** Controlador de prueba: escribe y falla según cómo se declaren sus dependencias (issue #96). */
final class ProbeFailingController extends Controller
{
    public function formRequest(ProbeRejectingFormRequest $request): never
    {
        throw new \LogicException('no se llega: el FormRequest ya ha respondido');
    }

    public function throwResponse(): never
    {
        AuditItem::query()->create(['name' => 'parcial']);

        response()->json(['data' => 'rechazado'], 409)->throwResponse();
    }
}
