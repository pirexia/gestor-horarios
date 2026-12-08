<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Auditoria\Models;

use App\Support\Audit\Auditable;
use App\Support\Audit\AuditValue;
use App\Support\Audit\RecordsAudit;
use App\Support\Organization\OrganizationModel;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** *Fixture* auditable SIN borrado lógico, que propaga `updated_at` a su elemento (`$touches`). */
final class AuditLine extends OrganizationModel implements Auditable
{
    use HasUlids;
    use RecordsAudit;

    protected $table = 'audit_probe_lines';

    protected $fillable = ['item_id', 'label', 'note'];

    /** @var list<string> */
    protected $touches = ['item'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /** @return array<string, AuditValue> */
    public function auditValuePolicy(): array
    {
        return ['item_id' => AuditValue::Valor, 'label' => AuditValue::Valor, 'note' => AuditValue::Oculto];
    }

    /** @return list<string> */
    public function sensitiveAttributes(): array
    {
        return [];
    }

    /** @return BelongsTo<AuditItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(AuditItem::class, 'item_id');
    }
}
