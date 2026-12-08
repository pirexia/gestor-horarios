<?php

declare(strict_types=1);

namespace App\Support\Time;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;

/** Reloj del sistema sobre `Date::now()`: respeta `travelTo()` y `freezeTime()` en los tests (ADR-004 §13). */
final class SystemClock implements Clock
{
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::instance(Date::now())->utc();
    }
}
