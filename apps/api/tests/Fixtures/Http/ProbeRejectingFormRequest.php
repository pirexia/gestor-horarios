<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;

/** Valida siempre en falso y, como hacen muchas aplicaciones, responde con `HttpResponseException` (issue #96). */
final class ProbeRejectingFormRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['obligatorio' => ['required']];
    }

    protected function failedValidation(Validator $validator): void
    {
        AuditItem::query()->create(['name' => 'parcial']);

        throw new HttpResponseException(response()->json(['data' => 'rechazado'], 422));
    }
}
