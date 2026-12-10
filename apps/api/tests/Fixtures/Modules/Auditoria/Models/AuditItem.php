<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Auditoria\Models;

use App\Support\Audit\Auditable;
use App\Support\Audit\AuditValue;
use App\Support\Audit\RecordsAudit;
use App\Support\Organization\OrganizationModel;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** *Fixture* auditable con borrado lógico (spec 0.9, REQ-CORE-084 a 090). */
final class AuditItem extends OrganizationModel implements Auditable
{
    use HasUlids;
    use RecordsAudit;
    use SoftDeletes;

    protected $table = 'audit_probe_items';

    protected $fillable = ['name', 'note', 'api_token', 'quantity', 'status', 'sensitive_note'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['sensitive_note' => 'encrypted'];
    }

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /** @return array<string, AuditValue> */
    public function auditValuePolicy(): array
    {
        return [
            'name' => AuditValue::Valor,
            'note' => AuditValue::Oculto,
            'api_token' => AuditValue::Valor,
            'quantity' => AuditValue::Valor,
            'status' => AuditValue::Valor,
            'sensitive_note' => AuditValue::Oculto,
            'deleted_at' => AuditValue::Valor,
        ];
    }

    /** @return list<string> */
    public function sensitiveAttributes(): array
    {
        return ['sensitive_note'];
    }

    /** @return HasMany<AuditLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(AuditLine::class, 'item_id');
    }
}
