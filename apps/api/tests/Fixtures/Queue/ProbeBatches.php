<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

use Illuminate\Bus\PendingBatch;
use Illuminate\Support\Facades\Bus;
use Tests\Fixtures\Models\ProbeParent;

/** Lote de prueba (REQ-CORE-013): sin callbacks que capturen la fila ni datos de ella (ADR-002 §7.4). */
final class ProbeBatches
{
    public static function forRow(ProbeParent $parent): PendingBatch
    {
        return Bus::batch([new ProbeBatchJob])->name('lote-de-prueba-'.$parent->getKey())->onConnection('database');
    }
}
